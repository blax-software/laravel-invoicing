# Storage

`InvoiceStorage` hides where the PDF lives. `issue()` calls `store()`; consumers read:

```php
$invoice->pdf_url;   // string|null
$invoice->pdf_path;  // string|null — absolute path when the disk is local
$invoice->hasPdf();  // bool
app(InvoiceStorage::class)->contents($invoice); // bytes
```

## With `blax-software/laravel-files`

Detected when the `File` model exists and the `files` table is present. The PDF becomes a `File` (name = invoice number, extension `pdf`) linked to the invoice via the `filables` pivot with `as = 'invoice'`. `pdf_url` is the warehouse URL (`/warehouse/{file id}`). Re-storing replaces the previous `invoice` link so exactly one exists.

The invoice model does not use the `HasFiles` trait (the package must load without laravel-files) — use `InvoiceStorage::file($invoice)` to get the `File`.

## Without laravel-files

The PDF is written to `Storage::disk(invoicing.storage.disk)` at `invoicing.storage.path/{number}.pdf`. `pdf_url` is the disk URL when the driver supports one, otherwise `null`.

## `meta.pdf`

```json
{"driver": "files", "file_id": "…", "filename": "2026-00001.pdf"}
{"driver": "disk", "disk": "local", "path": "invoices/2026-00001.pdf", "filename": "2026-00001.pdf"}
```

Recorded per invoice, so installing laravel-files later does not orphan older PDFs.
