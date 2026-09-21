<?php

namespace Blax\Invoicing\Services;

use Blax\Invoicing\Enums\InvoiceStatus;
use Blax\Invoicing\Enums\TaxMode;
use Blax\Invoicing\Events\InvoiceCancelled;
use Blax\Invoicing\Events\InvoiceIssued;
use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Support\Money;
use Blax\Invoicing\Support\OrderReader;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The one entry point consumers use (also behind the `Invoicing` facade
 * and the `invoicing()` helper):
 *
 *   $invoice = Invoicing::fromOrder($order);            // draft → issued, PDF stored
 *   $invoice = Invoicing::fromOrder($order, ['issue' => false]);
 *   Invoicing::issue($invoice);
 *   Invoicing::cancel($invoice, 'duplicate');
 */
class InvoiceService
{
    public function __construct(
        protected InvoiceNumberService $numbers,
        protected InvoicePdfRenderer $renderer,
        protected InvoiceStorage $storage,
    ) {}

    /**
     * Build an invoice from an order-like object (see OrderReader for what
     * is understood).
     *
     * Options:
     *  - `locale`       en|de|pl (default: order locale → config default_locale)
     *  - `issue`        bool, default true → issue() right away
     *  - `service_date` date|string, default today
     *  - `notes`        free text printed under the totals
     *  - `tax_mode`     'vat'|'small_business' (default: config tax_mode)
     *  - `tax_rate`     basis points for every VAT line when the order has none
     *  - `currency`, `buyer`, `seller` overrides
     *  - `meta`         merged into invoice.meta
     */
    public function fromOrder(object $order, array $options = []): Invoice
    {
        $reader = new OrderReader($order);

        $taxMode = TaxMode::fromConfig($options['tax_mode'] ?? null);
        $locale = $this->resolveLocale($options['locale'] ?? $reader->locale());
        $currency = strtoupper((string) ($options['currency'] ?? $reader->currency()));
        $seller = array_merge((array) config('invoicing.seller', []), (array) ($options['seller'] ?? []));
        $buyer = array_merge($reader->buyer(), (array) ($options['buyer'] ?? []));

        $lines = $this->buildLines($reader, $taxMode, $locale, $options);

        $meta = array_filter([
            'order_id' => $reader->id(),
            'order_reference' => $reader->reference(),
            'small_business_note' => $taxMode === TaxMode::SmallBusiness ? $this->smallBusinessNote($locale) : null,
        ], fn ($v) => $v !== null) + (array) ($options['meta'] ?? []);

        $invoice = DB::transaction(function () use ($order, $taxMode, $locale, $currency, $seller, $buyer, $lines, $meta, $options) {
            /** @var Invoice $invoice */
            $invoice = $this->invoiceModel()::query()->make([
                'status' => InvoiceStatus::Draft,
                'currency' => $currency,
                'locale' => $locale,
                'tax_mode' => $taxMode,
                'seller' => $seller,
                'buyer' => $buyer,
                'service_date' => isset($options['service_date']) ? Carbon::parse($options['service_date']) : now(),
                'notes' => $options['notes'] ?? null,
                'meta' => $meta,
            ]);

            if ($order instanceof Model) {
                $invoice->invoiceable()->associate($order);
            }

            $invoice->save();

            foreach ($lines as $sort => $line) {
                $invoice->lines()->create($line + ['sort' => $sort]);
            }

            $invoice->load('lines')->recalculateTotals()->save();

            return $invoice;
        });

        if ($options['issue'] ?? true) {
            return $this->issue($invoice);
        }

        return $invoice;
    }

    /**
     * Assign the number (once), stamp issued_at/due_at, render + store the
     * PDF and fire InvoiceIssued. Calling it on an issued invoice is a no-op
     * that returns the invoice unchanged; cancelled invoices cannot be issued.
     */
    public function issue(Invoice $invoice): Invoice
    {
        if ($invoice->isIssued()) {
            return $invoice;
        }

        if ($invoice->isCancelled()) {
            throw new \LogicException("Invoice {$invoice->number} is cancelled and cannot be issued.");
        }

        DB::transaction(function () use ($invoice) {
            $issuedAt = now();

            if (! $invoice->number) {
                [$year, $sequence] = $this->numbers->nextSequence((int) $issuedAt->format('Y'));

                $invoice->number = $this->numbers->format($year, $sequence);
                $invoice->year = $year;
                $invoice->sequence = $sequence;
            }

            $invoice->issued_at = $issuedAt;
            $invoice->due_at = $issuedAt->copy()->addDays((int) config('invoicing.due_days', 14))->startOfDay();
            $invoice->service_date ??= $issuedAt->copy()->startOfDay();
            $invoice->status = InvoiceStatus::Issued;

            if ($invoice->relationLoaded('lines') || $invoice->subtotal_net === 0) {
                $invoice->recalculateTotals();
            }

            $invoice->save();
        });

        $this->storage->store($invoice, $this->renderer->render($invoice));

        InvoiceIssued::dispatch($invoice);

        return $invoice;
    }

    /**
     * Cancel. The number is never reused — the sequence stays gapless and the
     * cancelled row documents the gap.
     */
    public function cancel(Invoice $invoice, ?string $reason = null): Invoice
    {
        if ($invoice->isCancelled()) {
            return $invoice;
        }

        $invoice->status = InvoiceStatus::Cancelled;
        $invoice->meta = array_merge($invoice->meta ?? [], array_filter([
            'cancelled_at' => now()->toIso8601String(),
            'cancel_reason' => $reason,
        ]));
        $invoice->save();

        InvoiceCancelled::dispatch($invoice, $reason);

        return $invoice;
    }

    /** Draw the next invoice number without creating an invoice. */
    public function number(?int $year = null): string
    {
        return $this->numbers->next($year);
    }

    /** Render (but do not store) the PDF bytes. */
    public function render(Invoice $invoice): string
    {
        return $this->renderer->render($invoice);
    }

    /** The live (non-cancelled) invoice for an order, if any. */
    public function findForOrder(object $order): ?Invoice
    {
        $query = $this->invoiceModel()::query()
            ->where('status', '!=', InvoiceStatus::Cancelled->value)
            ->orderByDesc('created_at');

        if ($order instanceof Model) {
            return $query->forInvoiceable($order)->first();
        }

        $id = (new OrderReader($order))->id();

        return $id === null ? null : $query->where('meta->order_id', $id)->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Internals
    |--------------------------------------------------------------------------
    */

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildLines(OrderReader $reader, TaxMode $taxMode, string $locale, array $options): array
    {
        $includeTax = (bool) config('invoicing.vat.prices_include_tax', true);
        $fallbackRate = $this->fallbackRate($reader, $options);

        $lines = [];

        foreach ($reader->items() as $item) {
            $rate = $taxMode === TaxMode::SmallBusiness ? 0 : ($item['tax_rate'] ?? $fallbackRate);

            $lines[] = $this->line($item['description'], $item['quantity'], $item['amount'], $rate, $includeTax, $item['meta'] ?? []);
        }

        if (($shipping = $reader->amountShipping()) > 0) {
            $rate = $taxMode === TaxMode::SmallBusiness ? 0 : $fallbackRate;
            $lines[] = $this->line(__('invoicing::invoice.shipping', [], $locale), 1, $shipping, $rate, $includeTax, ['type' => 'shipping']);
        }

        if (($discount = $reader->amountDiscount()) > 0) {
            $rate = $taxMode === TaxMode::SmallBusiness ? 0 : $fallbackRate;
            $lines[] = $this->line(__('invoicing::invoice.discount', [], $locale), 1, -$discount, $rate, $includeTax, ['type' => 'discount']);
        }

        return $lines;
    }

    /**
     * One line from a charged amount. In VAT mode with gross prices the net
     * is derived (B2C); with net prices the tax is added on top (B2B).
     */
    protected function line(string $description, float $quantity, int $amount, int $rate, bool $includeTax, array $meta = []): array
    {
        if ($rate <= 0) {
            $net = $amount;
            $tax = 0;
        } elseif ($includeTax) {
            $net = Money::netFromGross($amount, $rate);
            $tax = $amount - $net;
        } else {
            $net = $amount;
            $tax = Money::taxOnNet($net, $rate);
        }

        return [
            'description' => $description,
            'quantity' => $quantity,
            'unit_net' => Money::round($net / max($quantity, 0.001)),
            'tax_rate' => $rate,
            'line_net' => $net,
            'line_tax' => $tax,
            'line_gross' => $net + $tax,
            'meta' => $meta ?: null,
        ];
    }

    /**
     * Rate for lines that carry none: explicit option → derived from the
     * order's own amount_tax / amount_subtotal → config default.
     */
    protected function fallbackRate(OrderReader $reader, array $options): int
    {
        if (isset($options['tax_rate'])) {
            return (int) $options['tax_rate'];
        }

        $tax = $reader->amountTax();
        $subtotal = $reader->amountSubtotal();

        if ($tax !== null && $tax > 0 && $subtotal !== null && $subtotal > 0) {
            $base = config('invoicing.vat.prices_include_tax', true) ? $subtotal - $tax : $subtotal;

            if ($base > 0) {
                // Snap to 0.1 % steps: the order stored rounded cents, so the
                // raw ratio is off by a few basis points (545 / 5455 → 999 → 1000).
                return (int) (round($tax / $base * 1000) * 10);
            }
        }

        return (int) config('invoicing.vat.default_rate', 2000);
    }

    protected function resolveLocale(?string $locale): string
    {
        $default = (string) config('invoicing.default_locale', 'en');
        $supported = (array) config('invoicing.locales', ['en', 'de', 'pl']);

        $locale = strtolower(substr((string) ($locale ?: $default), 0, 2));

        $locale = match ($locale) {
            'at' => 'de',
            default => $locale,
        };

        return in_array($locale, $supported, true) ? $locale : ($supported[0] ?? $default);
    }

    protected function smallBusinessNote(string $locale): string
    {
        $notes = (array) config('invoicing.small_business.note', []);

        return $notes[$locale]
            ?? $notes[config('invoicing.default_locale', 'en')]
            ?? $notes['en']
            ?? __('invoicing::invoice.small_business_note', [], $locale);
    }

    /** @return class-string<Invoice> */
    protected function invoiceModel(): string
    {
        return config('invoicing.models.invoice', Invoice::class);
    }
}
