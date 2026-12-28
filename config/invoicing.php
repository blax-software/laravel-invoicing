<?php

use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Models\InvoiceLine;
use Blax\Invoicing\Models\InvoiceSequence;

return [

    /*
    |--------------------------------------------------------------------------
    | Seller
    |--------------------------------------------------------------------------
    |
    | Snapshotted onto every invoice at creation time, so later changes to
    | these values never alter an already-issued invoice. `logo` is an
    | absolute filesystem path to a PNG/JPG/SVG; it is embedded into the PDF.
    |
    */
    'seller' => [
        'name' => env('INVOICING_SELLER_NAME', env('APP_NAME', 'Seller')),
        'line1' => env('INVOICING_SELLER_LINE1'),
        'line2' => env('INVOICING_SELLER_LINE2'),
        'postal_code' => env('INVOICING_SELLER_POSTAL_CODE'),
        'city' => env('INVOICING_SELLER_CITY'),
        'country' => env('INVOICING_SELLER_COUNTRY', 'AT'),
        'email' => env('INVOICING_SELLER_EMAIL'),
        'phone' => env('INVOICING_SELLER_PHONE'),
        'uid' => env('INVOICING_SELLER_UID'),
        // Company register number and court, printed as given (e.g. 'FN 123456a, Landesgericht Linz').
        'register' => env('INVOICING_SELLER_REGISTER'),
        'iban' => env('INVOICING_SELLER_IBAN'),
        'bic' => env('INVOICING_SELLER_BIC'),
        'logo' => env('INVOICING_SELLER_LOGO'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tax mode
    |--------------------------------------------------------------------------
    |
    | `vat`            — lines carry a VAT rate, totals show net / VAT / gross.
    | `small_business` — Austrian Kleinunternehmerregelung: every line at 0 %,
    |                    gross-only totals and the legal note printed on the PDF.
    |
    */
    'tax_mode' => env('INVOICING_TAX_MODE', 'vat'),

    'vat' => [
        // Basis points: 2000 = 20 %. Used when the order carries no explicit rate.
        'default_rate' => (int) env('INVOICING_VAT_DEFAULT_RATE', 2000),

        // B2C shops quote gross prices; the net is derived per line. Set to
        // false when your order amounts are net and VAT is added on top.
        'prices_include_tax' => (bool) env('INVOICING_PRICES_INCLUDE_TAX', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tax regime (needs blax-software/laravel-accounting 0.2 or later)
    |--------------------------------------------------------------------------
    |
    | A sale the regime of the seller's country declares VAT-free (reverse
    | charge, intra-community supply, export) is written at 0 % with the
    | regime's legal sentences printed on the PDF. `country` null = the
    | seller's country; `supply_kind` is `goods` or `service` and is
    | overridden per invoice with the `supply_kind` option.
    |
    */
    'regime' => [
        'enabled' => true,
        'country' => env('INVOICING_REGIME_COUNTRY'),
        'supply_kind' => env('INVOICING_SUPPLY_KIND', 'goods'),
    ],

    'small_business' => [
        'note' => [
            'de' => 'Umsatzsteuerbefreit gemäß § 6 Abs. 1 Z 27 UStG (Kleinunternehmerregelung).',
            'en' => 'VAT exempt under § 6 (1) 27 of the Austrian VAT Act (small business scheme).',
            'pl' => 'Zwolnione z VAT na podstawie § 6 ust. 1 pkt 27 austriackiej ustawy o VAT (UStG) – zasada małego przedsiębiorcy.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Numbering
    |--------------------------------------------------------------------------
    |
    | Gapless per year. Placeholders: {prefix}, {year}, {seq} and {seq:N}
    | (zero-padded to N digits). Default renders e.g. `2026-00042`.
    |
    */
    'number' => [
        'format' => env('INVOICING_NUMBER_FORMAT', '{prefix}{year}-{seq:5}'),
        'prefix' => env('INVOICING_NUMBER_PREFIX', ''),
    ],

    // Timezone of the calendar dates on an invoice: the year in the number, the
    // printed invoice date, the due and the service date. Timestamps stay in the
    // app timezone. Null = app timezone; set it when the app runs in UTC, e.g.
    // `Europe/Vienna`, or invoices around midnight carry the wrong day and year.
    'timezone' => env('INVOICING_TIMEZONE'),

    // Payment term: due_at = issued_at + due_days.
    'due_days' => (int) env('INVOICING_DUE_DAYS', 14),

    // Locale used when neither the caller nor the order specifies one.
    'default_locale' => env('INVOICING_DEFAULT_LOCALE', 'en'),

    // Locales the package ships translations for; anything else falls back
    // to `default_locale`.
    'locales' => ['en', 'de', 'pl'],

    /*
    |--------------------------------------------------------------------------
    | Auto-issue (needs blax-software/laravel-shop)
    |--------------------------------------------------------------------------
    |
    | When true, `Blax\Shop\Events\OrderPaid` creates and issues one invoice
    | per order (idempotent — a cancelled invoice allows a new one).
    |
    */
    'auto_issue' => (bool) env('INVOICING_AUTO_ISSUE', false),

    /*
    |--------------------------------------------------------------------------
    | Mail (needs blax-software/laravel-mail)
    |--------------------------------------------------------------------------
    |
    | `mailbox` is a Mailbox id; null picks the first mailbox that canSend().
    |
    */
    'mail' => [
        'enabled' => (bool) env('INVOICING_MAIL_ENABLED', false),
        'mailbox' => env('INVOICING_MAIL_MAILBOX'),

        // Also mail issued credit notes and stornos (own subject and text).
        'corrections' => (bool) env('INVOICING_MAIL_CORRECTIONS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | With laravel-files installed the PDF becomes a File attached to the
    | invoice (role `invoice`). Otherwise it lands on `disk` under `path`.
    |
    */
    'storage' => [
        'disk' => env('INVOICING_STORAGE_DISK', 'local'),
        'path' => env('INVOICING_STORAGE_PATH', 'invoices'),
    ],

    'pdf' => [
        'paper' => env('INVOICING_PDF_PAPER', 'a4'),
        'orientation' => 'portrait',
        // DejaVu Sans ships with dompdf and covers German umlauts and Polish diacritics.
        'font' => env('INVOICING_PDF_FONT', 'DejaVu Sans'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    */
    'models' => [
        'invoice' => Invoice::class,
        'invoice_line' => InvoiceLine::class,
        'invoice_sequence' => InvoiceSequence::class,
    ],

    'tables' => [
        'invoices' => 'invoices',
        'invoice_lines' => 'invoice_lines',
        'invoice_sequences' => 'invoice_sequences',
    ],
];
