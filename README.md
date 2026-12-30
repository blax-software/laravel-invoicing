[![Blax Software OSS](https://raw.githubusercontent.com/blax-software/laravel-workkit/master/art/oss-initiative-banner.svg)](https://github.com/blax-software)

# Laravel Invoicing

[![PHP Version](https://img.shields.io/badge/php-%5E8.2-blue)](https://php.net)
[![Laravel](https://img.shields.io/badge/laravel-10.x--13.x-orange)](https://laravel.com)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

Invoices for Laravel shops: gapless per-year numbering, VAT or Austrian small-business (Kleinunternehmer) mode, localized PDFs (en / de / pl) rendered with dompdf, and optional auto-issue on `OrderPaid`, storage through `laravel-files` and delivery through `laravel-mail`.

> [!NOTE]
> Not on Packagist yet. Add the VCS repository (see [Installation](#installation)).

## Features

- **Gapless numbering** — `invoice_sequences` holds one counter per year, read with `lockForUpdate()` inside a transaction. Cancelled invoices keep their number; nothing is ever reused. Format is configurable (`{prefix}{year}-{seq:5}` → `2026-00042`).
- **Two tax modes** — `vat` (per-line rate in basis points, net / VAT-per-rate / gross totals, gross- or net-quoted prices) and `small_business` (every line at 0 %, gross-only totals, the § 6 Abs. 1 Z 27 UStG note in the invoice's language).
- **From any order** — `Invoicing::fromOrder($order)` understands a `blax-software/laravel-shop` `Order` (purchases, `billing_address` snapshot, `customer`, `amount_*`) and any plain object exposing `items` + `billing_address`. Seller and buyer are snapshotted as JSON so later config changes never rewrite an issued invoice.
- **Localized PDF** — A4, DejaVu Sans (German umlauts and Polish diacritics), publishable Blade view, labels in `lang/{en,de,pl}/invoice.php`, page numbers, seller footer with UID / IBAN / BIC.
- **Storage that adapts** — with `laravel-files` the PDF is a `File` attached to the invoice with role `invoice` (`$invoice->pdf_url` is the warehouse URL); without it the PDF lives on a Laravel disk under `invoices/{number}.pdf` (`$invoice->pdf_path`).
- **Auto-issue** — `invoicing.auto_issue=true` + `laravel-shop` → one invoice per paid order, idempotent.
- **Mail** — `invoicing.mail.enabled=true` + `laravel-mail` → `InvoiceIssued` sends a localized mail from a `Mailbox` with the PDF attached.
- **Reverse charge and intra-community supply**: with `laravel-accounting` 0.2 or later installed (the Austrian regime is built in), the regime of the seller's country writes a VAT-free sale at 0 % with its legal sentence in the invoice language ([docs/tax-modes.md](docs/tax-modes.md)).
- **Credit notes and storno**: `Invoicing::storno()` reverses an issued invoice, `Invoicing::creditNote()` credits part of it. Each is a new document with its own gapless number that references the original ([docs/corrections.md](docs/corrections.md)).
- **Events** — `InvoiceIssued`, `InvoiceCancelled`.
- **Soft dependencies** — `laravel-shop`, `laravel-files` and `laravel-mail` are detected at runtime; only `dompdf/dompdf` and `laravel-workkit` are required.

## Roadmap

Storno, VAT notes from the accounting regime, payments and open items, dunning, offers and recurring invoices are planned as additive versions that compose small packages: [docs/roadmap.md](docs/roadmap.md).

## Requirements

| | |
|---|---|
| PHP | 8.2+ |
| Laravel | 10, 11, 12 or 13 |
| Required | `dompdf/dompdf ^3.1`, `blax-software/laravel-workkit` |
| Optional | `blax-software/laravel-shop`, `blax-software/laravel-files`, `blax-software/laravel-mail`, `blax-software/laravel-accounting` |

## Installation

```bash
composer config repositories.laravel-invoicing vcs https://github.com/blax-software/laravel-invoicing.git
composer require blax-software/laravel-invoicing:^0.4

php artisan vendor:publish --tag=invoicing-config
php artisan migrate
```

The service provider and the `Invoicing` facade are auto-discovered. Migrations load from the package; publish them with `--tag=invoicing-migrations` only if you need to change them. `--tag=invoicing-views` and `--tag=invoicing-lang` publish the PDF template and the translations; `--tag=invoicing` publishes everything.

## Configuration

`config/invoicing.php`, every key env-overridable:

```php
'seller' => [ 'name', 'line1', 'line2', 'postal_code', 'city', 'country', 'email', 'phone', 'uid', 'iban', 'bic', 'logo' ],

'tax_mode' => env('INVOICING_TAX_MODE', 'vat'),        // vat | small_business
'vat' => [
    'default_rate' => 2000,                             // basis points, used when the order carries no rate
    'prices_include_tax' => true,                       // B2C gross prices → net derived per line
],
'small_business' => ['note' => ['de' => '…', 'en' => '…', 'pl' => '…']],

'number' => ['format' => '{prefix}{year}-{seq:5}', 'prefix' => ''],
'timezone' => null,                                     // calendar dates and year of the number, e.g. Europe/Vienna; null = app timezone
'due_days' => 14,
'default_locale' => 'en',
'locales' => ['en', 'de', 'pl'],

'auto_issue' => false,                                  // needs laravel-shop
'mail' => ['enabled' => false, 'mailbox' => null],      // needs laravel-mail; null = first mailbox that canSend()
'storage' => ['disk' => 'local', 'path' => 'invoices'], // fallback when laravel-files is absent
'pdf' => ['paper' => 'a4', 'orientation' => 'portrait', 'font' => 'DejaVu Sans'],
```

Typical `.env` for an Austrian small business:

```ini
INVOICING_TAX_MODE=small_business
INVOICING_TIMEZONE=Europe/Vienna
INVOICING_SELLER_NAME="Nirioci e.U."
INVOICING_SELLER_LINE1="Hauptstraße 1"
INVOICING_SELLER_POSTAL_CODE=1010
INVOICING_SELLER_CITY=Wien
INVOICING_SELLER_COUNTRY=AT
INVOICING_SELLER_EMAIL=office@example.com
INVOICING_SELLER_IBAN="AT61 1904 3002 3457 3201"
INVOICING_SELLER_BIC=BKAUATWW
INVOICING_AUTO_ISSUE=true
INVOICING_MAIL_ENABLED=true
```

## Quick start

```php
use Blax\Invoicing\Facades\Invoicing;

// From a laravel-shop Order (or any order-like object) — creates, numbers,
// renders + stores the PDF and fires InvoiceIssued.
$invoice = Invoicing::fromOrder($order);

$invoice->number;      // "2026-00001"
$invoice->total_gross; // 6490 (cents)
$invoice->pdf_url;     // warehouse URL (laravel-files) or disk URL / null
$invoice->pdf_path;    // absolute path on the disk

// Draft first, issue later
$draft = Invoicing::fromOrder($order, ['issue' => false, 'locale' => 'de', 'notes' => 'Danke!']);
Invoicing::issue($draft);

// Cancel — the number stays reserved, InvoiceCancelled fires
Invoicing::cancel($invoice, 'duplicate');

// Peek at / draw the next number without an invoice
Invoicing::number();          // current year
Invoicing::number(2027);

// The live (non-cancelled) invoice for an order
Invoicing::findForOrder($order);
```

`invoicing()` is the helper equivalent of the facade.

### `fromOrder` options

| Option | Default | |
|---|---|---|
| `locale` | order locale → `default_locale` | `en`, `de`, `pl` (`at` maps to `de`) |
| `issue` | `true` | `false` keeps the invoice a draft |
| `service_date` | today | date or parsable string |
| `notes` | `null` | free text printed under the totals |
| `tax_mode` | config | `vat` or `small_business` for this invoice only |
| `tax_rate` | derived / config | basis points for VAT lines that carry none |
| `currency`, `buyer`, `seller`, `meta` | from order / config | overrides |

### What counts as an order

`Blax\Invoicing\Support\OrderReader` reads, in order:

1. a laravel-shop `Order`: `directPurchases()` / `purchases()` (description from the product name, `quantity`, `amount`), `billing_address` (JSON: `name, email, phone, line1, line2, postal_code, city, state, country, uid`), `customer` (name / email fallback), `currency`, `amount_shipping`, `amount_discount`, `amount_tax` / `amount_subtotal` (to derive the VAT rate), `meta.locale`;
2. any object or array with `items` (each `name|description`, `quantity`, `amount` or `unit_price`, optional `tax_rate`), plus the same top-level fields.

Shipping and discount become their own lines. In `vat` mode with `prices_include_tax` the net is derived per line (`gross · 10000 / (10000 + rate)`), otherwise VAT is added on top.

## Data model

| Table | Columns |
|---|---|
| `invoices` | uuid `id`, `number` (unique), `year`, `sequence`, `status` (`draft\|issued\|cancelled`), `issued_at`, `due_at`, `service_date`, `currency`, `locale`, `tax_mode`, `seller` JSON, `buyer` JSON, `invoiceable_type/id` (morph), `subtotal_net`, `tax_total`, `total_gross` (cents), `notes`, `meta` |
| `invoice_lines` | uuid `id`, `invoice_id`, `sort`, `description`, `quantity` (decimal 12,3), `unit_net`, `tax_rate` (basis points), `line_net`, `line_tax`, `line_gross`, `meta` |
| `invoice_sequences` | `year` (pk), `last` |

`meta.pdf` records where the PDF lives (`{driver: files, file_id}` or `{driver: disk, disk, path}`), `meta.order_reference` the order number, `meta.small_business_note` the note text frozen at creation.

## Events and listeners

| Event | When |
|---|---|
| `Blax\Invoicing\Events\InvoiceIssued` | after number, PDF and storage — `$event->invoice` |
| `Blax\Invoicing\Events\InvoiceCancelled` | after cancel — `$event->invoice`, `$event->reason` |

| Listener | Registered when |
|---|---|
| `IssueInvoiceOnOrderPaid` on `Blax\Shop\Events\OrderPaid` | `invoicing.auto_issue` and laravel-shop installed |
| `SendInvoiceMail` on `InvoiceIssued` | `invoicing.mail.enabled` and laravel-mail installed |

Both re-check their config switch at handle time. The mail listener skips (and logs) when the buyer has no e-mail or no mailbox can send — issuing never fails because of delivery.

## Documentation

| Guide | |
|---|---|
| [Installation & configuration](docs/installation.md) | Setup, publishing, env keys |
| [Invoices from orders](docs/invoices-from-orders.md) | The order contract, options, line math |
| [Numbering](docs/numbering.md) | Gapless sequences, format, concurrency |
| [Tax modes](docs/tax-modes.md) | VAT vs. small business, rounding |
| [PDF](docs/pdf.md) | Template, fonts, logo, customising the view |
| [Storage](docs/storage.md) | laravel-files vs. disk, `pdf_url` / `pdf_path` |
| [Mail](docs/mail.md) | Delivery through laravel-mail |
| [Events](docs/events.md) | Hooks for your own workflows |

## Testing

```bash
composer test            # Orchestra Testbench, sqlite in memory
composer test:coverage   # the same, fails when a line of src/ has no test (needs pcov)
composer lint            # Laravel Pint
```

Tests that need laravel-shop / laravel-files / laravel-mail skip when the package is absent. `laravel-accounting` is not public; without it `tests/Fixtures/accounting-contract.php` stands in and `AustrianRegimeNotesTest` skips.

## Maintainer

Maintained by [Blax Software](https://www.blax.at/laravel), a software practice in Austria. Bugs and pull requests go to this repository; for project work, write to office@blax.at.

## License

MIT

## Star History

<a href="https://www.star-history.com/?repos=blax-software%2Flaravel-invoicing&type=date&legend=top-left">
 <picture>
   <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/chart?repos=blax-software/laravel-invoicing&type=date&theme=dark&legend=top-left" />
   <source media="(prefers-color-scheme: light)" srcset="https://api.star-history.com/chart?repos=blax-software/laravel-invoicing&type=date&legend=top-left" />
   <img alt="Star History Chart" src="https://api.star-history.com/chart?repos=blax-software/laravel-invoicing&type=date&legend=top-left" />
 </picture>
</a>
