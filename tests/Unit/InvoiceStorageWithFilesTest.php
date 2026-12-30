<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Files\FilesServiceProvider;
use Blax\Files\Models\Filable;
use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\InvoicingServiceProvider;
use Blax\Invoicing\Services\InvoiceStorage;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\TestCase;

/**
 * With blax-software/laravel-files installed the PDF becomes a File
 * attached to the invoice with role `invoice`.
 */
class InvoiceStorageWithFilesTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        if (! class_exists(FilesServiceProvider::class)) {
            return [InvoicingServiceProvider::class];
        }

        return [InvoicingServiceProvider::class, FilesServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(FilesServiceProvider::class)) {
            $this->markTestSkipped('blax-software/laravel-files is not installed.');
        }
    }

    public function test_pdf_is_stored_as_a_file_attached_with_role_invoice(): void
    {
        $this->assertTrue(app(InvoiceStorage::class)->usesFiles());

        $invoice = Invoicing::fromOrder(FakeOrder::typical());

        $this->assertSame('files', $invoice->meta['pdf']['driver']);

        $file = app(InvoiceStorage::class)->file($invoice);
        $this->assertNotNull($file);
        $this->assertSame('pdf', $file->extension);
        $this->assertStringStartsWith('%PDF-', $file->getContents());

        $pivot = Filable::query()
            ->where('filable_type', $invoice->getMorphClass())
            ->where('filable_id', $invoice->getKey())
            ->where('as', 'invoice')
            ->first();

        $this->assertNotNull($pivot);
        $this->assertSame($file->id, $pivot->file_id);

        $this->assertSame(url('warehouse/'.$file->id), $invoice->pdf_url);
        $this->assertTrue($invoice->hasPdf());
        $this->assertSame($file->path, $invoice->pdf_path);
        $this->assertStringStartsWith('%PDF-', app(InvoiceStorage::class)->contents($invoice));
    }

    public function test_re_storing_replaces_the_previous_invoice_link(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical());
        $first = $invoice->meta['pdf']['file_id'];

        app(InvoiceStorage::class)->store($invoice, Invoicing::render($invoice));

        $this->assertNotSame($first, $invoice->fresh()->meta['pdf']['file_id']);
        $this->assertSame(1, Filable::query()
            ->where('filable_id', $invoice->getKey())
            ->where('as', 'invoice')
            ->count());
    }

    public function test_a_deleted_file_is_reported_missing(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical());
        $storage = app(InvoiceStorage::class);
        $storage->file($invoice)->delete();

        $this->assertFalse($invoice->hasPdf());
        $this->assertNull($invoice->pdf_url);
        $this->assertNull($invoice->pdf_path);
        $this->assertNull($storage->contents($invoice));
    }
}
