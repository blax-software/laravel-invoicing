<?php

namespace Blax\Invoicing\Services;

use Blax\Files\Models\Filable;
use Blax\Files\Models\File;
use Blax\Invoicing\Models\Invoice;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Where the rendered PDF lives. Consumers never care which backend is
 * active — they read `$invoice->pdf_url` / `$invoice->pdf_path`.
 *
 *  - laravel-files installed → a `File` model holds the bytes and is linked
 *    to the invoice through the `filables` pivot with role `invoice`;
 *    `url()` is the warehouse URL.
 *  - otherwise → `Storage::disk(config('invoicing.storage.disk'))` under
 *    `config('invoicing.storage.path')/{number}.pdf`; `url()` is the disk's
 *    URL when the driver supports one, else null; `path()` is always set.
 *
 * The chosen backend is recorded in `invoice.meta.pdf` so a later install
 * of laravel-files does not orphan older invoices.
 */
class InvoiceStorage
{
    public function usesFiles(): bool
    {
        return class_exists(File::class)
            && class_exists(Filable::class)
            && $this->schemaHas(config('files.table_names.files', 'files'));
    }

    /** Persist the PDF bytes for the invoice and record where they went. */
    public function store(Invoice $invoice, string $pdf): Invoice
    {
        $filename = $this->filename($invoice);

        if ($this->usesFiles()) {
            $meta = $this->storeWithFiles($invoice, $pdf, $filename);
        } else {
            $meta = $this->storeOnDisk($pdf, $filename);
        }

        $invoice->meta = array_merge($invoice->meta ?? [], ['pdf' => $meta]);
        $invoice->save();

        return $invoice;
    }

    public function exists(Invoice $invoice): bool
    {
        $meta = $invoice->meta['pdf'] ?? null;

        if (! $meta) {
            return false;
        }

        if (($meta['driver'] ?? null) === 'files') {
            return $this->file($invoice) !== null;
        }

        return Storage::disk($meta['disk'])->exists($meta['path']);
    }

    public function contents(Invoice $invoice): ?string
    {
        $meta = $invoice->meta['pdf'] ?? null;

        if (! $meta) {
            return null;
        }

        if (($meta['driver'] ?? null) === 'files') {
            return $this->file($invoice)?->getContents();
        }

        $disk = Storage::disk($meta['disk']);

        return $disk->exists($meta['path']) ? $disk->get($meta['path']) : null;
    }

    public function url(Invoice $invoice): ?string
    {
        $meta = $invoice->meta['pdf'] ?? null;

        if (! $meta) {
            return null;
        }

        if (($meta['driver'] ?? null) === 'files') {
            return $this->file($invoice)?->url;
        }

        try {
            return Storage::disk($meta['disk'])->url($meta['path']);
        } catch (\Throwable) {
            return null;
        }
    }

    public function path(Invoice $invoice): ?string
    {
        $meta = $invoice->meta['pdf'] ?? null;

        if (! $meta) {
            return null;
        }

        if (($meta['driver'] ?? null) === 'files') {
            return $this->file($invoice)?->path;
        }

        return Storage::disk($meta['disk'])->path($meta['path']);
    }

    public function filename(Invoice $invoice): string
    {
        $base = $invoice->number ?: $invoice->getKey();

        return preg_replace('/[^A-Za-z0-9_.-]+/', '_', (string) $base).'.pdf';
    }

    /** The laravel-files File model behind the invoice, when that backend is active. */
    public function file(Invoice $invoice): ?object
    {
        $meta = $invoice->meta['pdf'] ?? null;

        if (! $meta || ($meta['driver'] ?? null) !== 'files' || ! class_exists(File::class)) {
            return null;
        }

        $model = config('files.models.file', File::class);

        return $model::query()->find($meta['file_id']);
    }

    /*
    |--------------------------------------------------------------------------
    | Backends
    |--------------------------------------------------------------------------
    */

    protected function storeWithFiles(Invoice $invoice, string $pdf, string $filename): array
    {
        $fileModel = config('files.models.file', File::class);
        $pivotModel = config('files.models.filable', Filable::class);

        /** @var File $file */
        $file = new $fileModel;
        $file->name = pathinfo($filename, PATHINFO_FILENAME);
        $file->extension = 'pdf';
        $file->type = 'application/pdf';
        $file->disk = config('invoicing.storage.disk') ?: config('files.disk', 'local');
        $file->save();
        $file->putContents($pdf);

        // Replace any previous PDF for this invoice (re-issue after a failed
        // mail run, for instance) so exactly one `invoice` link exists.
        $pivotModel::query()
            ->where('filable_type', $invoice->getMorphClass())
            ->where('filable_id', $invoice->getKey())
            ->where('as', 'invoice')
            ->delete();

        $pivotModel::query()->create([
            'file_id' => $file->getKey(),
            'filable_type' => $invoice->getMorphClass(),
            'filable_id' => $invoice->getKey(),
            'as' => 'invoice',
        ]);

        return [
            'driver' => 'files',
            'file_id' => (string) $file->getKey(),
            'filename' => $filename,
        ];
    }

    protected function storeOnDisk(string $pdf, string $filename): array
    {
        $disk = (string) config('invoicing.storage.disk', 'local');
        $dir = trim((string) config('invoicing.storage.path', 'invoices'), '/');
        $path = ($dir !== '' ? $dir.'/' : '').$filename;

        Storage::disk($disk)->put($path, $pdf);

        return [
            'driver' => 'disk',
            'disk' => $disk,
            'path' => $path,
            'filename' => $filename,
        ];
    }

    protected function schemaHas(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }
}
