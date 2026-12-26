# Installation & configuration

```bash
composer config repositories.laravel-invoicing vcs https://github.com/blax-software/laravel-invoicing.git
composer require blax-software/laravel-invoicing:dev-master
php artisan vendor:publish --tag=invoicing-config
php artisan migrate
```

## Publishing tags

| Tag | Publishes |
|---|---|
| `invoicing-config` | `config/invoicing.php` |
| `invoicing-migrations` | the three migrations (they also load straight from the package) |
| `invoicing-views` | `resources/views/vendor/invoicing/invoice.blade.php` |
| `invoicing-lang` | `lang/vendor/invoicing/{en,de,pl}/{invoice,mail}.php` |
| `invoicing` | all of the above |

## Environment keys

| Key | Default | |
|---|---|---|
| `INVOICING_SELLER_NAME` … `INVOICING_SELLER_LOGO` | — | seller block; `LOGO` is an absolute path to a PNG/JPG/SVG |
| `INVOICING_TAX_MODE` | `vat` | `vat` or `small_business` |
| `INVOICING_VAT_DEFAULT_RATE` | `2000` | basis points |
| `INVOICING_PRICES_INCLUDE_TAX` | `true` | gross-quoted prices (B2C) |
| `INVOICING_NUMBER_FORMAT` | `{prefix}{year}-{seq:5}` | |
| `INVOICING_NUMBER_PREFIX` | `` | |
| `INVOICING_DUE_DAYS` | `14` | |
| `INVOICING_DEFAULT_LOCALE` | `en` | |
| `INVOICING_AUTO_ISSUE` | `false` | needs laravel-shop |
| `INVOICING_MAIL_ENABLED` | `false` | needs laravel-mail |
| `INVOICING_MAIL_MAILBOX` | — | Mailbox id; empty = first mailbox that `canSend()` |
| `INVOICING_MAIL_CORRECTIONS` | `true` | also mail issued credit notes and stornos |
| `INVOICING_REGIME_COUNTRY` | seller country | country of the laravel-accounting regime |
| `INVOICING_SUPPLY_KIND` | `goods` | `goods` or `service`, passed to the regime |
| `INVOICING_STORAGE_DISK` | `local` | disk fallback when laravel-files is absent |
| `INVOICING_STORAGE_PATH` | `invoices` | |
| `INVOICING_PDF_PAPER` | `a4` | |
| `INVOICING_PDF_FONT` | `DejaVu Sans` | ships with dompdf, covers de + pl |

## Custom models / tables

`invoicing.models.*` and `invoicing.tables.*` let you subclass `Invoice`, `InvoiceLine`, `InvoiceSequence` or rename the tables. Subclasses must extend the package models.
