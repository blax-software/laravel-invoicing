<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Enums\InvoiceStatus;
use Blax\Invoicing\Events\InvoiceCancelled;
use Blax\Invoicing\Events\InvoiceIssued;
use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Services\InvoiceNumberService;
use Blax\Invoicing\Services\InvoiceService;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\TestCase;
use Illuminate\Support\Facades\Event;

/**
 * A number is given once and never lost (docs/numbering.md), also when two
 * requests hold their own copy of the same draft.
 */
class InvoiceIssueOnceTest extends TestCase
{
    private function draft(): Invoice
    {
        return Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false]);
    }

    public function test_a_second_copy_of_the_draft_keeps_the_number_of_the_first(): void
    {
        $first = $this->draft();
        $second = Invoice::query()->findOrFail($first->id);
        Event::fake([InvoiceIssued::class]);

        Invoicing::issue($first);
        $returned = Invoicing::issue($second);

        $number = now()->format('Y').'-00001';
        $this->assertSame($number, $first->fresh()->number);
        $this->assertSame($second, $returned);
        $this->assertSame($number, $second->number);
        $this->assertTrue($second->isIssued());
        $this->assertSame(1, app(InvoiceNumberService::class)->current());
        Event::assertDispatchedTimes(InvoiceIssued::class, 1);
    }

    public function test_a_draft_cancelled_elsewhere_gets_no_number(): void
    {
        $stale = $this->draft();
        Invoicing::cancel(Invoice::query()->findOrFail($stale->id));

        try {
            Invoicing::issue($stale);
            $this->fail('A cancelled invoice was issued.');
        } catch (\LogicException) {
            $this->assertNull($stale->fresh()->number);
            $this->assertTrue($stale->fresh()->isCancelled());
            $this->assertSame(0, app(InvoiceNumberService::class)->current());
        }
    }

    public function test_changes_made_to_the_draft_are_kept_when_it_is_issued(): void
    {
        $draft = $this->draft();
        $draft->notes = 'Danke!';

        Invoicing::issue($draft);

        $this->assertSame('Danke!', $draft->fresh()->notes);
        $this->assertSame(InvoiceStatus::Issued, $draft->fresh()->status);
    }

    public function test_cancelling_twice_keeps_the_first_reason_and_fires_once(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical());
        Event::fake([InvoiceCancelled::class]);

        Invoicing::cancel($invoice, 'duplicate');
        Invoicing::cancel($invoice, 'something else');

        $this->assertSame('duplicate', $invoice->fresh()->meta['cancel_reason']);
        Event::assertDispatchedTimes(InvoiceCancelled::class, 1);
    }

    public function test_a_line_knows_its_invoice_and_its_rate_in_percent(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['tax_rate' => 1050]);

        $this->assertTrue($invoice->lines[0]->invoice->is($invoice));
        $this->assertSame(10.5, $invoice->lines[0]->tax_percent);
    }

    public function test_an_unknown_locale_falls_back_to_the_configured_default(): void
    {
        config()->set('invoicing.default_locale', 'de');

        $this->assertSame('de', Invoicing::fromOrder(FakeOrder::typical(['locale' => 'fr']))->locale);
        $this->assertSame('pl', Invoicing::fromOrder(FakeOrder::typical(['locale' => 'pl_PL']))->locale);

        // A default the package has no texts for ends at the first supported locale.
        config()->set('invoicing.default_locale', 'fr');
        $this->assertSame('en', Invoicing::fromOrder(FakeOrder::typical())->locale);
    }

    public function test_the_helper_gives_the_service_and_never_replaces_a_function_of_the_app(): void
    {
        // The app has an invoicing() by now; loading the file again must not clash.
        require __DIR__.'/../../src/helpers.php';

        $this->assertSame(app(InvoiceService::class), invoicing());
    }
}
