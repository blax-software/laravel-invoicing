<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\InvoicingServiceProvider;
use Blax\Invoicing\Services\InvoiceStorage;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\Fixtures\RemoteDisk;
use Blax\Invoicing\Tests\TestCase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

/** Without the `files` table the PDF goes to a plain disk (docs/storage.md). */
class InvoiceStorageOnDiskTest extends TestCase
{
    private function storage(): InvoiceStorage
    {
        return app(InvoiceStorage::class);
    }

    public function test_the_pdf_is_written_under_its_number_and_can_be_read_back(): void
    {
        config()->set('invoicing.storage', ['disk' => 'public', 'path' => '/bills/']);

        $invoice = Invoicing::fromOrder(FakeOrder::typical());

        $path = "bills/{$invoice->number}.pdf";
        $this->assertSame(
            ['driver' => 'disk', 'disk' => 'public', 'path' => $path, 'filename' => "{$invoice->number}.pdf"],
            $invoice->fresh()->meta['pdf'],
        );
        $this->assertSame("http://localhost/storage/{$path}", $invoice->pdf_url);
        $this->assertSame(Storage::disk('public')->path($path), $invoice->pdf_path);
        $this->assertStringStartsWith('%PDF-', $this->storage()->contents($invoice));
        $this->assertNull($this->storage()->file($invoice));
    }

    public function test_a_draft_has_no_pdf_yet(): void
    {
        $draft = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false]);

        $this->assertFalse($draft->hasPdf());
        $this->assertNull($draft->pdf_url);
        $this->assertNull($draft->pdf_path);
        $this->assertNull($this->storage()->contents($draft));
    }

    public function test_a_pdf_deleted_from_the_disk_is_reported_missing(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical());
        unlink($invoice->pdf_path);

        $this->assertFalse($invoice->hasPdf());
        $this->assertNull($this->storage()->contents($invoice));
    }

    public function test_a_disk_without_urls_gives_null(): void
    {
        RemoteDisk::register('archive');
        config()->set('invoicing.storage.disk', 'archive');

        $invoice = Invoicing::fromOrder(FakeOrder::typical());

        $this->assertNull($invoice->pdf_url);
        $this->assertTrue($invoice->hasPdf());
    }

    public function test_a_database_that_cannot_be_asked_means_no_files_backend(): void
    {
        config()->set('database.default', 'gone');

        try {
            $this->assertFalse($this->storage()->usesFiles());
        } finally {
            config()->set('database.default', 'testing');
        }
    }

    public function test_only_the_console_prepares_what_can_be_published(): void
    {
        $running = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = $running->getValue($this->app);
        $published = ServiceProvider::$publishes;

        try {
            ServiceProvider::$publishes = [];
            $running->setValue($this->app, false);
            (new InvoicingServiceProvider($this->app))->boot();
            $this->assertSame([], ServiceProvider::pathsToPublish(InvoicingServiceProvider::class));

            $running->setValue($this->app, true);
            (new InvoicingServiceProvider($this->app))->boot();
            $this->assertEqualsCanonicalizing(
                [config_path('invoicing.php'), database_path('migrations'), resource_path('views/vendor/invoicing'), lang_path('vendor/invoicing')],
                array_values(ServiceProvider::pathsToPublish(InvoicingServiceProvider::class)),
            );
        } finally {
            $running->setValue($this->app, $before);
            ServiceProvider::$publishes = $published;
        }
    }
}
