# laravel-invoicing — notes for agents

`blax-software/laravel-invoicing`, namespace `Blax\Invoicing`. Invoices with gapless numbering, VAT / Austrian small-business mode, localized dompdf PDFs (en/de/pl). Soft-depends on laravel-shop (orders, `OrderPaid`), laravel-files (PDF storage), laravel-mail (delivery) and laravel-accounting (tax regime), all detected with `class_exists`, never required.

## Map

| Path | Role |
| --- | --- |
| `src/InvoicingServiceProvider.php` | config merge, singletons, migrations/views/lang, publishing, optional listener wiring |
| `src/Services/InvoiceService.php` | `fromOrder()`, `issue()`, `cancel()`, `storno()`, `creditNote()`, `number()`, `render()`, `findForOrder()`: the public API (facade `Invoicing`, helper `invoicing()`) |
| `src/Services/InvoiceNumberService.php` | gapless counter: `invoice_sequences` row per year, `lockForUpdate()` in a transaction |
| `src/Services/InvoicePdfRenderer.php` | Blade `invoicing::invoice` → dompdf; `html()` for tests/previews; page numbers via canvas |
| `src/Services/InvoiceStorage.php` | files-backend (File + `filables` pivot, role `invoice`) or disk-backend; records `meta.pdf` |
| `src/Enums/InvoiceKind.php` | `invoice`, `credit_note`, `storno`; corrections carry `corrects_id` and negative lines (docs/corrections.md) |
| `src/Support/RegimeNotes.php` | asks the laravel-accounting regime of the seller's country for legal sentences; any note means the sale is VAT-free (lines at 0 %, notes frozen in `meta.tax_notes`); never throws for a missing or not-ready regime |
| `src/Support/OrderReader.php` | reads items / buyer / amounts / locale from a shop Order or any order-like object |
| `src/Support/InvoiceDate.php` | calendar days and year in `invoicing.timezone`; use it for every date on an invoice, never `now()->format()` |
| `src/Support/Money.php` | cents math (`netFromGross`, `taxOnNet`) and display formatting |
| `src/Listeners/IssueInvoiceOnOrderPaid.php` | auto-issue, idempotent per order (cancelled invoices make room) |
| `src/Listeners/SendInvoiceMail.php` | builds `OutboundMail` + `OutboundAttachment` (path preferred — queue payloads are JSON), dispatches via `MailDispatcher` |
| `config/invoicing.php` | seller snapshot, tax_mode, vat.*, small_business.note per locale, number.format/prefix, timezone, due_days, locales, auto_issue, mail.*, storage.*, pdf.* |
| `lang/{en,de,pl}/{invoice,mail}.php` | every label on the PDF and the mail subject/body — keep the three files key-identical |
| `resources/views/invoice.blade.php` | the PDF template (publishable) |
| `database/migrations/` | `invoices`, `invoice_lines`, `invoice_sequences` (auto-loaded, publishable) |
| `tests/` | Testbench + sqlite; `tests/Fixtures/FakeOrder` runs the suite without laravel-shop; `ShopIntegrationTest`, `InvoiceStorageWithFilesTest`, `SendInvoiceMailTest` skip when the soft dependency is absent |

## Rules

- Money is integer cents; rates are basis points (2000 = 20 %). Totals are sums of lines; never recompute a stored invoice.
- Numbers are assigned in `issue()` only, once, and never reused. Cancelling keeps the number. Credit notes and stornos share the invoice series.
- An issued invoice is corrected with `storno()` or `creditNote()`, never edited. Corrections are negative, never exceed the original's gross, and `findForOrder()` skips them.
- Sub-packages (laravel-accounting with its built-in Austrian regime, laravel-ledger) are soft dependencies, detected with `class_exists` like shop, files and mail; the roadmap is `docs/roadmap.md`.
- Seller and buyer are JSON snapshots on the invoice — do not read config when rendering an existing invoice.
- Additive changes only for consumers (they require a version range such as `^0.4`): add config keys with defaults, add methods, never change semantics.
- Translations: a new key goes into all three locales with real text. German and Polish use the informal register (du / Ty).
- `composer test` and `composer lint` must be green before a commit. Push `master` to both remotes (`origin` GitHub, `forgejo`).

## Consumer wiring (nirioci-shop)

`composer require blax-software/laravel-invoicing:^0.4` (+ VCS repo entry), publish config, `INVOICING_AUTO_ISSUE=true`, `INVOICING_TAX_MODE=small_business`, `timezone` `Europe/Vienna`, seller from env. The order page reads `Invoicing::findForOrder($order)?->pdf_url`.
