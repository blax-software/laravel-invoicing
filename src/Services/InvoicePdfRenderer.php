<?php

namespace Blax\Invoicing\Services;

use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Support\InvoiceDate;
use Blax\Invoicing\Support\Money;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;

/**
 * Renders `invoicing::invoice` (publishable Blade view) to PDF with dompdf.
 *
 * The view is rendered with the app locale switched to the invoice's
 * locale, so `__('invoicing::invoice.*')` labels, number and date formats
 * follow the invoice, not the current request.
 */
class InvoicePdfRenderer
{
    public function render(Invoice $invoice): string
    {
        $html = $this->html($invoice);

        $options = new Options;
        $options->set('defaultFont', config('invoicing.pdf.font', 'DejaVu Sans'));
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isPhpEnabled', false);
        $options->set('chroot', dirname(__DIR__, 2));

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper(config('invoicing.pdf.paper', 'a4'), config('invoicing.pdf.orientation', 'portrait'));
        $dompdf->render();

        $this->stampPageNumbers($dompdf, $invoice);

        return (string) $dompdf->output();
    }

    /** The HTML the PDF is built from — handy for previews and tests. */
    public function html(Invoice $invoice): string
    {
        $invoice->loadMissing('lines');

        $locale = $invoice->locale ?: config('invoicing.default_locale', 'en');
        $previous = app()->getLocale();

        app()->setLocale($locale);

        try {
            return View::make('invoicing::invoice', $this->viewData($invoice, $locale))->render();
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function viewData(Invoice $invoice, string $locale): array
    {
        $currency = $invoice->currency ?: 'EUR';
        $money = fn (int $cents) => Money::format($cents, $currency, $locale);
        $date = fn ($d) => $d ? $d->translatedFormat($this->dateFormat($locale)) : null;

        $breakdown = collect($invoice->taxBreakdown())
            ->map(fn (array $row, int $rate) => [
                'rate' => $rate,
                'percent' => rtrim(rtrim(number_format($rate / 100, 2, '.', ''), '0'), '.'),
                'net' => $money($row['net']),
                'tax' => $money($row['tax']),
            ])
            ->values()
            ->all();

        $correctsAt = $invoice->meta['corrects_issued_at'] ?? null;

        return [
            'invoice' => $invoice,
            'locale' => $locale,
            'title' => __('invoicing::invoice.'.$invoice->kind->value, [], $locale),
            'isCorrection' => $invoice->isCorrection(),
            'correctsNumber' => $invoice->meta['corrects_number'] ?? null,
            'correctsDate' => $correctsAt ? $date(Carbon::parse($correctsAt)) : null,
            'reason' => $invoice->meta['reason'] ?? null,
            'taxNotes' => array_values(array_filter(array_map(fn ($n) => $n['text'] ?? null, (array) ($invoice->meta['tax_notes'] ?? [])))),
            'seller' => $invoice->seller ?? [],
            'buyer' => $invoice->buyer ?? [],
            'lines' => $invoice->lines,
            'money' => $money,
            'quantity' => fn (float $q) => Money::quantity($q),
            'percent' => fn (int $rate) => rtrim(rtrim(number_format($rate / 100, 2, '.', ''), '0'), '.'),
            'issuedAt' => $invoice->issued_at ? $date(InvoiceDate::local($invoice->issued_at)) : null,
            'dueAt' => $date($invoice->due_at),
            'serviceDate' => $date($invoice->service_date),
            'taxBreakdown' => $breakdown,
            'smallBusiness' => $invoice->isSmallBusiness(),
            'smallBusinessNote' => $invoice->isSmallBusiness() ? $this->smallBusinessNote($invoice, $locale) : null,
            'logo' => $this->logoDataUri($invoice->seller['logo'] ?? null),
            'font' => config('invoicing.pdf.font', 'DejaVu Sans'),
        ];
    }

    public function smallBusinessNote(Invoice $invoice, ?string $locale = null): string
    {
        $locale ??= $invoice->locale ?: config('invoicing.default_locale', 'en');
        $notes = (array) config('invoicing.small_business.note', []);

        return $invoice->meta['small_business_note']
            ?? $notes[$locale]
            ?? $notes[config('invoicing.default_locale', 'en')]
            ?? $notes['en']
            ?? __('invoicing::invoice.small_business_note', [], $locale);
    }

    /**
     * "Page 1 of 2" bottom-right on every page, localized. Done through the
     * canvas API so the Blade view needs no inline PHP (isPhpEnabled stays off).
     */
    protected function stampPageNumbers(Dompdf $dompdf, Invoice $invoice): void
    {
        $canvas = $dompdf->getCanvas();
        $locale = $invoice->locale ?: config('invoicing.default_locale', 'en');
        $font = $dompdf->getFontMetrics()->getFont(config('invoicing.pdf.font', 'DejaVu Sans'));
        $text = __('invoicing::invoice.page', ['current' => '{PAGE_NUM}', 'total' => '{PAGE_COUNT}'], $locale);

        // Top-right, inside the page margin, clear of the fixed footer.
        $canvas->page_text($canvas->get_width() - 51 - 100, 30, $text, $font, 8, [0.4, 0.4, 0.4]);
    }

    protected function dateFormat(string $locale): string
    {
        return match ($locale) {
            'de' => 'd.m.Y',
            'pl' => 'd.m.Y',
            default => 'Y-m-d',
        };
    }

    protected function logoDataUri(?string $path): ?string
    {
        if (! $path || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'svg' => 'image/svg+xml',
            'gif' => 'image/gif',
            default => null,
        };

        if (! $mime) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path));
    }
}
