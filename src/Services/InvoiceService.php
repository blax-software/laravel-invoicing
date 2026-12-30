<?php

namespace Blax\Invoicing\Services;

use Blax\Invoicing\Enums\InvoiceKind;
use Blax\Invoicing\Enums\InvoiceStatus;
use Blax\Invoicing\Enums\TaxMode;
use Blax\Invoicing\Events\InvoiceCancelled;
use Blax\Invoicing\Events\InvoiceIssued;
use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Support\InvoiceDate;
use Blax\Invoicing\Support\Money;
use Blax\Invoicing\Support\OrderReader;
use Blax\Invoicing\Support\RegimeNotes;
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
 *   Invoicing::storno($issued, 'wrong address');         // reverses a whole issued invoice
 *   Invoicing::creditNote($issued, [['line' => $id, 'quantity' => 1]], 'returned');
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
     *  - `regime`       country code of the tax regime (default: invoicing.regime.country, else the seller's country)
     *  - `supply_kind`  `goods` or `service`, passed to the regime (default: invoicing.regime.supply_kind)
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
        $taxNotes = [];

        // A tax regime (laravel-accounting) can declare the sale VAT-free:
        // reverse charge, intra-community supply, export. Then every line is
        // rewritten at 0 % and the legal sentences are frozen on the invoice.
        if ($taxMode === TaxMode::Vat) {
            $date = isset($options['service_date']) ? Carbon::parse($options['service_date']) : InvoiceDate::day();
            $taxNotes = RegimeNotes::for($lines, $seller, $buyer, $locale, $date, $options);

            if ($taxNotes !== []) {
                $lines = $this->buildLines($reader, $taxMode, $locale, $options, zeroRated: true);
            }
        }

        $meta = array_filter([
            'order_id' => $reader->id(),
            'order_reference' => $reader->reference(),
            'small_business_note' => $taxMode === TaxMode::SmallBusiness ? $this->smallBusinessNote($locale) : null,
            'tax_notes' => $taxNotes ?: null,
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
                'service_date' => isset($options['service_date']) ? Carbon::parse($options['service_date']) : InvoiceDate::day(),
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
     * What counts is the stored state: a draft that was issued through another
     * copy keeps its number, and this copy is refreshed to match.
     */
    public function issue(Invoice $invoice): Invoice
    {
        if ($invoice->isIssued()) {
            return $invoice;
        }

        if ($invoice->isCancelled()) {
            throw new \LogicException("Invoice {$invoice->number} is cancelled and cannot be issued.");
        }

        $issued = DB::transaction(function () use ($invoice) {
            // Lock the row so two requests issuing the same draft queue up and
            // the second one sees what the first one did.
            $stored = $this->invoiceModel()::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

            if ($stored?->isIssued()) {
                return false;
            }

            if ($stored?->isCancelled()) {
                throw new \LogicException("Invoice {$stored->number} is cancelled and cannot be issued.");
            }

            $issuedAt = now();

            if (! $invoice->number) {
                [$year, $sequence] = $this->numbers->nextSequence(InvoiceDate::year($issuedAt));

                $invoice->number = $this->numbers->format($year, $sequence);
                $invoice->year = $year;
                $invoice->sequence = $sequence;
            }

            $invoice->issued_at = $issuedAt;
            // A credit note or storno is not payable, so it has no due date.
            $invoice->due_at = $invoice->isCorrection()
                ? null
                : InvoiceDate::day($issuedAt)->addDays((int) config('invoicing.due_days', 14));
            $invoice->service_date ??= InvoiceDate::day($issuedAt);
            $invoice->status = InvoiceStatus::Issued;

            if ($invoice->relationLoaded('lines') || $invoice->subtotal_net === 0) {
                $invoice->recalculateTotals();
            }

            $invoice->save();

            return true;
        });

        if (! $issued) {
            return $invoice->refresh();
        }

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

    /**
     * Reverse a whole issued invoice. Writes a storno invoice with every line
     * negated, its own number from the same gapless series and `corrects_id`
     * pointing at the original, which stays untouched (issued is final).
     *
     * Only an issued, normal invoice without other corrections can be
     * stornoed; use creditNote() for the remainder after a partial credit.
     *
     * Options: `issue` (bool, default true), `locale`, `notes`, `meta`.
     */
    public function storno(Invoice $original, ?string $reason = null, array $options = []): Invoice
    {
        return $this->correct($original, InvoiceKind::Storno, null, $reason, $options);
    }

    /**
     * Credit part of an issued invoice. Each entry of `$lines` is either
     *
     *  - `['line' => <invoice line id>, 'quantity' => 1.0]` credit units of an
     *    original line at its unit price and rate (quantity omitted = what is
     *    still left of that line), or
     *  - `['description' => '…', 'net' => cents | 'gross' => cents,
     *    'tax_rate' => bp, 'quantity' => 1]` a free-form amount.
     *
     * The sum of all live corrections can never exceed the original's gross
     * total. Same options as storno().
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function creditNote(Invoice $original, array $lines, ?string $reason = null, array $options = []): Invoice
    {
        if ($lines === []) {
            throw new \InvalidArgumentException('A credit note needs at least one line.');
        }

        return $this->correct($original, InvoiceKind::CreditNote, $lines, $reason, $options);
    }

    /** The live (non-cancelled) invoice for an order, if any. */
    public function findForOrder(object $order): ?Invoice
    {
        $query = $this->invoiceModel()::query()
            ->where('kind', InvoiceKind::Invoice->value)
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
     * @param  array<int, array<string, mixed>>|null  $requested  null = every line (storno)
     */
    protected function correct(Invoice $original, InvoiceKind $kind, ?array $requested, ?string $reason, array $options): Invoice
    {
        $correction = DB::transaction(function () use ($original, $kind, $requested, $reason, $options) {
            // Lock the original so two concurrent corrections queue up and
            // the credit limit below is checked against the final state.
            /** @var Invoice $locked */
            $locked = $this->invoiceModel()::query()->whereKey($original->getKey())->lockForUpdate()->firstOrFail();
            $locked->load('lines');

            if (! $locked->isIssued() || $locked->isCorrection()) {
                throw new \LogicException('Only an issued invoice can be corrected; a credit note or storno cannot be corrected itself.');
            }

            $live = $locked->corrections()->where('status', '!=', InvoiceStatus::Cancelled->value);

            if ($kind === InvoiceKind::Storno && $live->exists()) {
                throw new \LogicException("Invoice {$locked->number} already has corrections; credit the remainder with creditNote().");
            }

            $lines = $kind === InvoiceKind::Storno
                ? $this->stornoLines($locked)
                : $this->creditLines($locked, $requested ?? []);

            $gross = -array_sum(array_column($lines, 'line_gross'));

            if ($gross > $locked->creditableGross()) {
                throw new \LogicException(sprintf(
                    'Invoice %s has %d cents left to credit, %d requested.',
                    $locked->number,
                    $locked->creditableGross(),
                    $gross
                ));
            }

            $meta = array_filter([
                'reason' => $reason,
                'corrects_number' => $locked->number,
                'corrects_issued_at' => $locked->issued_at ? InvoiceDate::day($locked->issued_at)->toDateString() : null,
                'small_business_note' => $locked->meta['small_business_note'] ?? null,
                'tax_notes' => $locked->meta['tax_notes'] ?? null,
                'order_id' => $locked->meta['order_id'] ?? null,
                'order_reference' => $locked->meta['order_reference'] ?? null,
            ], fn ($v) => $v !== null) + (array) ($options['meta'] ?? []);

            /** @var Invoice $invoice */
            $invoice = $this->invoiceModel()::query()->make([
                'kind' => $kind,
                'corrects_id' => $locked->getKey(),
                'status' => InvoiceStatus::Draft,
                'currency' => $locked->currency,
                'locale' => $this->resolveLocale($options['locale'] ?? $locked->locale),
                'tax_mode' => $locked->tax_mode,
                'seller' => $locked->seller,
                'buyer' => $locked->buyer,
                'invoiceable_type' => $locked->invoiceable_type,
                'invoiceable_id' => $locked->invoiceable_id,
                'service_date' => $locked->service_date,
                'notes' => $options['notes'] ?? null,
                'meta' => $meta,
            ]);

            $invoice->save();

            foreach ($lines as $sort => $line) {
                $invoice->lines()->create($line + ['sort' => $sort]);
            }

            $invoice->load('lines')->recalculateTotals()->save();

            return $invoice;
        });

        if ($options['issue'] ?? true) {
            return $this->issue($correction);
        }

        return $correction;
    }

    /**
     * Every line of the original, negated exactly (no re-rounding).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function stornoLines(Invoice $original): array
    {
        return $original->lines->map(fn ($line) => [
            'description' => $line->description,
            'quantity' => -$line->quantity,
            'unit_net' => $line->unit_net,
            'tax_rate' => $line->tax_rate,
            'line_net' => -$line->line_net,
            'line_tax' => -$line->line_tax,
            'line_gross' => -$line->line_gross,
            'meta' => ['corrects_line' => $line->getKey()],
        ])->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $requested
     * @return array<int, array<string, mixed>>
     */
    protected function creditLines(Invoice $original, array $requested): array
    {
        // What earlier live corrections already took off each original line.
        $done = [];

        foreach ($original->corrections()->where('status', '!=', InvoiceStatus::Cancelled->value)->with('lines')->get() as $earlier) {
            foreach ($earlier->lines as $line) {
                if ($id = $line->meta['corrects_line'] ?? null) {
                    $done[$id]['quantity'] = ($done[$id]['quantity'] ?? 0.0) - $line->quantity;
                    $done[$id]['net'] = ($done[$id]['net'] ?? 0) - $line->line_net;
                    $done[$id]['tax'] = ($done[$id]['tax'] ?? 0) - $line->line_tax;
                }
            }
        }

        $out = [];

        foreach ($requested as $request) {
            if (isset($request['line'])) {
                $out[] = $this->creditOfLine($original, $request, $done);

                continue;
            }

            $out[] = $this->creditFreeForm($original, $request);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, array{quantity?:float, net?:int, tax?:int}>  $done  updated in place
     * @return array<string, mixed>
     */
    protected function creditOfLine(Invoice $original, array $request, array &$done): array
    {
        $source = $original->lines->firstWhere('id', $request['line']);

        if (! $source) {
            throw new \InvalidArgumentException("Line {$request['line']} does not belong to invoice {$original->number}.");
        }

        $id = $source->getKey();
        $left = $source->quantity - ($done[$id]['quantity'] ?? 0.0);
        $quantity = (float) ($request['quantity'] ?? $left);

        if ($quantity <= 0) {
            throw new \InvalidArgumentException('A credited quantity must be greater than zero.');
        }

        if ($quantity > $left + 0.0005) {
            throw new \LogicException("Line \"{$source->description}\" has only {$left} left to credit, {$quantity} requested.");
        }

        if (abs($quantity - $left) < 0.0005) {
            // Closing the line: take exactly what is left so credits add up to the original.
            $net = $source->line_net - ($done[$id]['net'] ?? 0);
            $tax = $source->line_tax - ($done[$id]['tax'] ?? 0);
        } else {
            $net = Money::round($source->unit_net * $quantity);
            $tax = Money::taxOnNet($net, $source->tax_rate);
        }

        $done[$id]['quantity'] = ($done[$id]['quantity'] ?? 0.0) + $quantity;
        $done[$id]['net'] = ($done[$id]['net'] ?? 0) + $net;
        $done[$id]['tax'] = ($done[$id]['tax'] ?? 0) + $tax;

        return [
            'description' => $source->description,
            'quantity' => -$quantity,
            'unit_net' => $source->unit_net,
            'tax_rate' => $source->tax_rate,
            'line_net' => -$net,
            'line_tax' => -$tax,
            'line_gross' => -($net + $tax),
            'meta' => ['corrects_line' => $id],
        ];
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    protected function creditFreeForm(Invoice $original, array $request): array
    {
        $description = (string) ($request['description'] ?? '');

        if ($description === '' || (! isset($request['net']) && ! isset($request['gross']))) {
            throw new \InvalidArgumentException('A free-form credit line needs a description and a net or gross amount.');
        }

        $quantity = (float) ($request['quantity'] ?? 1);
        $rate = $original->isSmallBusiness()
            ? 0
            : (int) ($request['tax_rate'] ?? $original->lines->max('tax_rate') ?? config('invoicing.vat.default_rate', 2000));

        $amount = (int) ($request['net'] ?? $request['gross']);

        if ($quantity <= 0 || $amount <= 0) {
            throw new \InvalidArgumentException('A credited amount and quantity must be greater than zero.');
        }

        if (isset($request['net'])) {
            $net = $amount;
            $tax = Money::taxOnNet($net, $rate);
        } else {
            $net = Money::netFromGross($amount, $rate);
            $tax = $amount - $net;
        }

        return [
            'description' => $description,
            'quantity' => -$quantity,
            'unit_net' => Money::round($net / $quantity),
            'tax_rate' => $rate,
            'line_net' => -$net,
            'line_tax' => -$tax,
            'line_gross' => -($net + $tax),
            'meta' => null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildLines(OrderReader $reader, TaxMode $taxMode, string $locale, array $options, bool $zeroRated = false): array
    {
        $includeTax = (bool) config('invoicing.vat.prices_include_tax', true);
        $fallbackRate = $this->fallbackRate($reader, $options);
        $noTax = $zeroRated || $taxMode === TaxMode::SmallBusiness;

        $lines = [];

        foreach ($reader->items() as $item) {
            $rate = $noTax ? 0 : ($item['tax_rate'] ?? $fallbackRate);

            $lines[] = $this->line($item['description'], $item['quantity'], $item['amount'], $rate, $includeTax, $item['meta'] ?? []);
        }

        if (($shipping = $reader->amountShipping()) > 0) {
            $rate = $noTax ? 0 : $fallbackRate;
            $lines[] = $this->line(__('invoicing::invoice.shipping', [], $locale), 1, $shipping, $rate, $includeTax, ['type' => 'shipping']);
        }

        if (($discount = $reader->amountDiscount()) > 0) {
            $rate = $noTax ? 0 : $fallbackRate;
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

        if (in_array($locale, $supported, true)) {
            return $locale;
        }

        return in_array($default, $supported, true) ? $default : ($supported[0] ?? $default);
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
