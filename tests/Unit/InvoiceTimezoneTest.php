<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\Services\InvoiceNumberService;
use Blax\Invoicing\Services\InvoicePdfRenderer;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\TestCase;

/** The app runs in UTC, the seller lives in Vienna: calendar dates follow the seller. */
class InvoiceTimezoneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'UTC', 'invoicing.timezone' => 'Europe/Vienna', 'invoicing.due_days' => 14]);
    }

    public function test_the_first_minutes_of_the_year_belong_to_the_new_year(): void
    {
        $this->travelTo('2026-12-31 23:30:00'); // 2027-01-01 00:30 in Vienna

        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => 'en'])->refresh();

        $this->assertSame('2027-00001', $invoice->number);
        $this->assertSame(2027, $invoice->year);
        $this->assertSame('2026-12-31 23:30:00', $invoice->issued_at->format('Y-m-d H:i:s'), 'the timestamp stays in the app timezone');
        $this->assertSame('2027-01-15', $invoice->due_at->toDateString());
        $this->assertSame('2027-01-01', $invoice->service_date->toDateString());

        $data = app(InvoicePdfRenderer::class)->viewData($invoice, 'de');
        $this->assertSame('01.01.2027', $data['issuedAt']);
        $this->assertSame('15.01.2027', $data['dueAt']);
        $this->assertSame('01.01.2027', $data['serviceDate']);
    }

    public function test_the_last_minutes_of_the_year_stay_in_the_old_year(): void
    {
        $this->travelTo('2026-12-31 22:59:59'); // 23:59:59 in Vienna

        $invoice = Invoicing::fromOrder(FakeOrder::typical())->refresh();

        $this->assertSame('2026-00001', $invoice->number);
        $this->assertSame('2026-12-31', $invoice->service_date->toDateString());
        $this->assertSame('31.12.2026', app(InvoicePdfRenderer::class)->viewData($invoice, 'de')['issuedAt']);
    }

    public function test_summer_time_counts_too(): void
    {
        $this->travelTo('2026-07-14 22:15:00'); // 2026-07-15 00:15 in Vienna

        $invoice = Invoicing::fromOrder(FakeOrder::typical())->refresh();

        $this->assertSame('2026-07-15', $invoice->service_date->toDateString());
        $this->assertSame('2026-07-29', $invoice->due_at->toDateString());
    }

    public function test_a_correction_quotes_the_local_date_of_the_original(): void
    {
        $this->travelTo('2026-12-31 23:30:00');
        $invoice = Invoicing::fromOrder(FakeOrder::typical());
        $storno = Invoicing::storno($invoice)->refresh();

        $this->assertSame('2027-00002', $storno->number);
        $this->assertSame('2027-01-01', $storno->meta['corrects_issued_at']);
        $this->assertSame('01.01.2027', app(InvoicePdfRenderer::class)->viewData($storno, 'de')['correctsDate']);
    }

    public function test_drawing_and_peeking_use_the_same_year(): void
    {
        $this->travelTo('2026-12-31 23:30:00');

        $this->assertSame('2027-00001', Invoicing::number());
        $this->assertSame(1, app(InvoiceNumberService::class)->current());
    }

    public function test_without_a_timezone_the_app_timezone_decides(): void
    {
        config(['invoicing.timezone' => null]);
        $this->travelTo('2026-12-31 23:30:00');

        $invoice = Invoicing::fromOrder(FakeOrder::typical())->refresh();

        $this->assertSame('2026-00001', $invoice->number);
        $this->assertSame('2026-12-31', $invoice->service_date->toDateString());
        $this->assertSame('31.12.2026', app(InvoicePdfRenderer::class)->viewData($invoice, 'de')['issuedAt']);
    }
}
