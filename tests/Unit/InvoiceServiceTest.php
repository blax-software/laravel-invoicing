<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Enums\InvoiceStatus;
use Blax\Invoicing\Enums\TaxMode;
use Blax\Invoicing\Events\InvoiceCancelled;
use Blax\Invoicing\Events\InvoiceIssued;
use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

class InvoiceServiceTest extends TestCase
{
    // ─── VAT mode ─────────────────────────────────────────────────

    public function test_vat_mode_with_gross_prices_derives_net_and_tax_per_line(): void
    {
        config()->set('invoicing.vat.prices_include_tax', true);
        config()->set('invoicing.vat.default_rate', 2000);

        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false]);

        $this->assertSame(TaxMode::Vat, $invoice->tax_mode);
        $this->assertCount(2, $invoice->lines);

        $ring = $invoice->lines[0];
        $this->assertSame('Silver ring', $ring->description);
        $this->assertSame(2.0, $ring->quantity);
        $this->assertSame(2000, $ring->tax_rate);
        $this->assertSame(2400, $ring->line_gross);
        $this->assertSame(2000, $ring->line_net);
        $this->assertSame(400, $ring->line_tax);
        $this->assertSame(1000, $ring->unit_net);

        $this->assertSame(5000, $invoice->subtotal_net);
        $this->assertSame(1000, $invoice->tax_total);
        $this->assertSame(6000, $invoice->total_gross);
        $this->assertSame([2000 => ['net' => 5000, 'tax' => 1000]], $invoice->taxBreakdown());
    }

    public function test_vat_mode_with_net_prices_adds_tax_on_top(): void
    {
        config()->set('invoicing.vat.prices_include_tax', false);

        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false, 'tax_rate' => 1000]);

        $this->assertSame(6000, $invoice->subtotal_net);
        $this->assertSame(600, $invoice->tax_total);
        $this->assertSame(6600, $invoice->total_gross);
        $this->assertSame(1000, $invoice->lines[0]->tax_rate);
    }

    public function test_vat_rate_is_derived_from_the_orders_own_tax_amount(): void
    {
        config()->set('invoicing.vat.prices_include_tax', true);
        config()->set('invoicing.vat.default_rate', 2000);

        // 6000 gross containing 10 % VAT → 545 tax on a 5455 net.
        $order = FakeOrder::typical(['amount_tax' => 545, 'amount_subtotal' => 6000]);

        $invoice = Invoicing::fromOrder($order, ['issue' => false]);

        $this->assertSame(1000, $invoice->lines[0]->tax_rate);
    }

    public function test_per_item_tax_rate_wins_over_the_fallback(): void
    {
        $order = FakeOrder::typical(['items' => [
            ['name' => 'Book', 'quantity' => 1, 'amount' => 1100, 'tax_rate' => 1000],
            ['name' => 'Ring', 'quantity' => 1, 'amount' => 1200],
        ]]);

        $invoice = Invoicing::fromOrder($order, ['issue' => false]);

        $this->assertSame(1000, $invoice->lines[0]->tax_rate);
        $this->assertSame(2000, $invoice->lines[1]->tax_rate);
        $this->assertSame(1000, $invoice->lines[0]->line_net);
        $this->assertSame(1000, $invoice->lines[1]->line_net);
        $this->assertSame([1000 => ['net' => 1000, 'tax' => 100], 2000 => ['net' => 1000, 'tax' => 200]], $invoice->taxBreakdown());
    }

    public function test_shipping_and_discount_become_their_own_lines(): void
    {
        $order = FakeOrder::typical(['amount_shipping' => 600, 'amount_discount' => 1200, 'amount_total' => 5400]);

        $invoice = Invoicing::fromOrder($order, ['issue' => false, 'locale' => 'de']);

        $this->assertCount(4, $invoice->lines);
        $this->assertSame('Versand', $invoice->lines[2]->description);
        $this->assertSame(600, $invoice->lines[2]->line_gross);
        $this->assertSame('Rabatt', $invoice->lines[3]->description);
        $this->assertSame(-1200, $invoice->lines[3]->line_gross);
        $this->assertSame(5400, $invoice->total_gross);
    }

    // ─── small-business mode ──────────────────────────────────────

    public function test_small_business_mode_writes_zero_tax_and_the_legal_note(): void
    {
        config()->set('invoicing.tax_mode', 'small_business');

        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false, 'locale' => 'de']);

        $this->assertSame(TaxMode::SmallBusiness, $invoice->tax_mode);
        $this->assertTrue($invoice->isSmallBusiness());

        foreach ($invoice->lines as $line) {
            $this->assertSame(0, $line->tax_rate);
            $this->assertSame(0, $line->line_tax);
            $this->assertSame($line->line_net, $line->line_gross);
        }

        $this->assertSame(6000, $invoice->subtotal_net);
        $this->assertSame(0, $invoice->tax_total);
        $this->assertSame(6000, $invoice->total_gross);
        $this->assertSame(
            'Umsatzsteuerbefreit gemäß § 6 Abs. 1 Z 27 UStG (Kleinunternehmerregelung).',
            $invoice->meta['small_business_note']
        );
    }

    public function test_small_business_note_follows_the_locale(): void
    {
        $en = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false, 'tax_mode' => 'small_business', 'locale' => 'en']);
        $pl = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false, 'tax_mode' => 'small_business', 'locale' => 'pl']);

        $this->assertStringContainsString('small business scheme', $en->meta['small_business_note']);
        $this->assertStringContainsString('małego przedsiębiorcy', $pl->meta['small_business_note']);
    }

    // ─── buyer / seller / locale ─────────────────────────────────

    public function test_buyer_is_snapshotted_from_billing_address(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false]);

        $this->assertSame('Anna Kowalska', $invoice->buyer['name']);
        $this->assertSame('anna@example.com', $invoice->buyer['email']);
        $this->assertSame('ul. Długa 5', $invoice->buyer['line1']);
        $this->assertSame('m. 3', $invoice->buyer['line2']);
        $this->assertSame('00-001', $invoice->buyer['postal_code']);
        $this->assertSame('Warszawa', $invoice->buyer['city']);
        $this->assertSame('PL', $invoice->buyer['country']);
        $this->assertNull($invoice->buyer['uid']);

        $this->assertSame('Nirioci e.U.', $invoice->seller['name']);
        $this->assertSame('ATU12345678', $invoice->seller['uid']);
    }

    public function test_buyer_falls_back_to_the_customer_when_no_billing_address(): void
    {
        $order = FakeOrder::typical([
            'billing_address' => null,
            'customer' => ['name' => 'Max Muster', 'email' => 'max@example.com'],
        ]);

        $invoice = Invoicing::fromOrder($order, ['issue' => false]);

        $this->assertSame('Max Muster', $invoice->buyer['name']);
        $this->assertSame('max@example.com', $invoice->buyer['email']);
        $this->assertNull($invoice->buyer['city']);
    }

    public function test_billing_address_accepts_a_json_string_and_an_object(): void
    {
        $asJson = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => json_encode(['name' => 'JSON Buyer', 'city' => 'Graz'])]), ['issue' => false]);
        $asObject = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => null, 'customer' => (object) ['email' => 'obj@example.com']]), ['issue' => false]);

        $this->assertSame('JSON Buyer', $asJson->buyer['name']);
        $this->assertSame('Graz', $asJson->buyer['city']);
        $this->assertSame('obj@example.com', $asObject->buyer['email']);
    }

    public function test_locale_resolution_prefers_option_then_order_then_config(): void
    {
        config()->set('invoicing.default_locale', 'en');

        $this->assertSame('pl', Invoicing::fromOrder(FakeOrder::typical(['locale' => 'de']), ['issue' => false, 'locale' => 'pl'])->locale);
        $this->assertSame('de', Invoicing::fromOrder(FakeOrder::typical(['locale' => 'de']), ['issue' => false])->locale);
        $this->assertSame('de', Invoicing::fromOrder(FakeOrder::typical(['meta' => ['locale' => 'at']]), ['issue' => false])->locale);
        $this->assertSame('en', Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false])->locale);
        $this->assertSame('en', Invoicing::fromOrder(FakeOrder::typical(['locale' => 'fr']), ['issue' => false])->locale);
    }

    // ─── issue / cancel ──────────────────────────────────────────

    public function test_from_order_issues_by_default_and_stores_the_pdf(): void
    {
        Event::fake([InvoiceIssued::class]);

        $invoice = Invoicing::fromOrder(FakeOrder::typical());

        $this->assertSame(InvoiceStatus::Issued, $invoice->status);
        $this->assertSame(now()->format('Y').'-00001', $invoice->number);
        $this->assertNotNull($invoice->issued_at);
        $this->assertSame(now()->addDays(14)->toDateString(), $invoice->due_at->toDateString());
        $this->assertSame(now()->toDateString(), $invoice->service_date->toDateString());
        $this->assertTrue($invoice->hasPdf());
        $this->assertSame('disk', $invoice->meta['pdf']['driver']);
        $this->assertTrue(Storage::disk('local')->exists('invoices/'.$invoice->number.'.pdf'));
        $this->assertStringEndsWith($invoice->number.'.pdf', $invoice->pdf_path);
        $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get('invoices/'.$invoice->number.'.pdf'));

        Event::assertDispatched(InvoiceIssued::class, fn ($e) => $e->invoice->is($invoice));
    }

    public function test_issue_assigns_the_number_only_once(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false]);

        $this->assertTrue($invoice->isDraft());
        $this->assertNull($invoice->number);

        Invoicing::issue($invoice);
        $number = $invoice->number;
        $issuedAt = $invoice->issued_at;

        Invoicing::issue($invoice);
        Invoicing::issue($invoice->fresh());

        $this->assertSame($number, $invoice->fresh()->number);
        $this->assertTrue($issuedAt->equalTo($invoice->fresh()->issued_at));
        $this->assertSame(1, Invoice::query()->count());
    }

    public function test_due_days_come_from_config(): void
    {
        config()->set('invoicing.due_days', 30);

        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['service_date' => '2026-09-01', 'notes' => 'Thanks!']);

        $this->assertSame(now()->addDays(30)->toDateString(), $invoice->due_at->toDateString());
        $this->assertSame('2026-09-01', $invoice->service_date->toDateString());
        $this->assertSame('Thanks!', $invoice->notes);
    }

    public function test_cancel_keeps_the_number_and_fires_the_event(): void
    {
        Event::fake([InvoiceCancelled::class]);

        $invoice = Invoicing::fromOrder(FakeOrder::typical());
        $number = $invoice->number;

        Invoicing::cancel($invoice, 'duplicate');

        $this->assertSame(InvoiceStatus::Cancelled, $invoice->fresh()->status);
        $this->assertSame($number, $invoice->fresh()->number);
        $this->assertSame('duplicate', $invoice->fresh()->meta['cancel_reason']);

        // The next invoice continues the sequence: numbers are never reused.
        $next = Invoicing::fromOrder(FakeOrder::typical());
        $this->assertSame(now()->format('Y').'-00002', $next->number);

        Event::assertDispatched(InvoiceCancelled::class, fn ($e) => $e->invoice->is($invoice) && $e->reason === 'duplicate');
    }

    public function test_cancelled_invoice_cannot_be_issued(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false]);
        Invoicing::cancel($invoice);

        $this->expectException(\LogicException::class);

        Invoicing::issue($invoice);
    }

    public function test_find_for_order_ignores_cancelled_invoices(): void
    {
        $order = FakeOrder::typical();

        $this->assertNull(Invoicing::findForOrder($order));

        $first = Invoicing::fromOrder($order);
        $this->assertTrue(Invoicing::findForOrder($order)->is($first));

        Invoicing::cancel($first);
        $this->assertNull(Invoicing::findForOrder($order));

        $second = Invoicing::fromOrder($order);
        $this->assertTrue(Invoicing::findForOrder($order)->is($second));
    }

    public function test_facade_number_draws_from_the_sequence(): void
    {
        $this->assertSame('2030-00001', Invoicing::number(2030));
        $this->assertSame('2030-00002', invoicing()->number(2030));
    }
}
