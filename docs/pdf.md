# PDF

`InvoicePdfRenderer::render(Invoice): string` returns PDF bytes; `html(Invoice): string` returns the intermediate HTML (handy for previews and tests). The app locale is switched to the invoice locale during rendering and restored afterwards.

## Layout

A4 portrait. Seller block top-left (with the logo when `seller.logo` points at a readable PNG/JPG/SVG — embedded as a data URI), buyer block beneath it, meta table top-right (number, date, service date, due date, order reference, seller UID), line table, totals block (net / per-rate VAT / gross, or gross-only plus the small-business note), payment terms, thank-you line, footer with seller address, register number (`seller.register`, when set), bank details, e-mail / phone, and "Page x of y".

## Fonts

`invoicing.pdf.font` defaults to DejaVu Sans, which ships with dompdf and covers German umlauts and Polish diacritics. Other fonts must be registered with dompdf first.

## Customising

```bash
php artisan vendor:publish --tag=invoicing-views   # resources/views/vendor/invoicing/invoice.blade.php
php artisan vendor:publish --tag=invoicing-lang    # lang/vendor/invoicing/{en,de,pl}/invoice.php
```

Variables available in the view: `$invoice`, `$seller`, `$buyer`, `$lines`, `$money(cents)`, `$quantity(float)`, `$percent(bp)`, `$issuedAt`, `$dueAt`, `$serviceDate`, `$taxBreakdown`, `$smallBusiness`, `$smallBusinessNote`, `$logo`, `$font`, `$locale`.

Remote resources and inline PHP are disabled in dompdf; keep assets inline.
