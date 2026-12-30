<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Accounting\Accounting;
use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\Services\InvoicePdfRenderer;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\Fixtures\StubRegime;
use Blax\Invoicing\Tests\TestCase;

/**
 * With blax-software/laravel-accounting installed, the regime of the
 * seller's country decides whether a sale is VAT-free and which legal
 * sentences the invoice carries. Without it a stand-in of its contract is used.
 */
class RegimeNotesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(Accounting::class)) {
            require_once __DIR__.'/../Fixtures/accounting-contract.php';
        }

        Accounting::flush();
        Accounting::extend('AT', fn () => new StubRegime);
        StubRegime::$calls = 0;
        StubRegime::$broken = false;
    }

    protected function tearDown(): void
    {
        Accounting::flush();

        parent::tearDown();
    }

    protected function foreignBuyer(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Muster GmbH',
            'email' => 'buchhaltung@muster.example',
            'line1' => 'Königsallee 1',
            'postal_code' => '40212',
            'city' => 'Düsseldorf',
            'country' => 'DE',
            'uid' => 'DE123456789',
        ], $overrides);
    }

    public function test_a_foreign_business_service_is_written_at_zero_percent_with_the_legal_sentence(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]), [
            'locale' => 'de',
            'supply_kind' => 'service',
        ]);

        foreach ($invoice->lines as $line) {
            $this->assertSame(0, $line->tax_rate);
            $this->assertSame(0, $line->line_tax);
        }

        $this->assertSame(6000, $invoice->subtotal_net);
        $this->assertSame(0, $invoice->tax_total);
        $this->assertSame(6000, $invoice->total_gross);
        $this->assertSame('reverse-charge', $invoice->meta['tax_notes'][0]['code']);
        $this->assertFalse($invoice->isSmallBusiness());

        $html = app(InvoicePdfRenderer::class)->html($invoice);
        $this->assertStringContainsString('Reverse Charge: Die Steuerschuld geht auf den Leistungsempfänger über.', $html);
        $this->assertStringContainsString('DE123456789', $html);
    }

    public function test_foreign_goods_get_the_intra_community_sentence_in_the_invoice_language(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]), ['locale' => 'en']);

        $this->assertSame('intra-community-supply', $invoice->meta['tax_notes'][0]['code']);
        $this->assertStringContainsString('VAT-exempt intra-community supply.', app(InvoicePdfRenderer::class)->html($invoice));
    }

    public function test_the_default_supply_kind_comes_from_config(): void
    {
        config()->set('invoicing.regime.supply_kind', 'service');

        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]));

        $this->assertSame('reverse-charge', $invoice->meta['tax_notes'][0]['code']);
    }

    public function test_a_domestic_or_private_buyer_keeps_the_normal_vat(): void
    {
        $domestic = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer(['country' => 'AT', 'uid' => 'ATU87654321'])]));
        $private = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer(['uid' => null])]));

        foreach ([$domestic, $private] as $invoice) {
            $this->assertSame(2000, $invoice->lines[0]->tax_rate);
            $this->assertSame(1000, $invoice->tax_total);
            $this->assertArrayNotHasKey('tax_notes', $invoice->meta);
        }
    }

    public function test_the_regime_is_never_asked_in_small_business_mode(): void
    {
        config()->set('invoicing.tax_mode', 'small_business');

        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]));

        $this->assertSame(0, StubRegime::$calls);
        $this->assertArrayNotHasKey('tax_notes', $invoice->meta);
        $this->assertTrue($invoice->isSmallBusiness());
    }

    public function test_it_can_be_switched_off_or_pointed_at_another_country(): void
    {
        config()->set('invoicing.regime.enabled', false);
        $off = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]));
        $this->assertSame(2000, $off->lines[0]->tax_rate);
        $this->assertSame(0, StubRegime::$calls);

        config()->set('invoicing.regime.enabled', true);
        $none = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]), ['regime' => 'CH']);
        $this->assertSame(2000, $none->lines[0]->tax_rate, 'no regime registered for CH');
        $this->assertSame(0, StubRegime::$calls);
    }

    public function test_a_regime_that_is_not_ready_never_stops_an_invoice(): void
    {
        StubRegime::$broken = true;

        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]));

        $this->assertSame(now()->format('Y').'-00001', $invoice->number);
        $this->assertSame(2000, $invoice->lines[0]->tax_rate);
        $this->assertArrayNotHasKey('tax_notes', $invoice->meta);
    }

    public function test_a_storno_keeps_the_zero_rated_lines_and_the_sentence(): void
    {
        $original = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]), ['supply_kind' => 'service']);
        $storno = Invoicing::storno($original);

        $this->assertSame(-6000, $storno->total_gross);
        $this->assertSame(0, $storno->tax_total);
        $this->assertSame($original->meta['tax_notes'], $storno->meta['tax_notes']);
        $this->assertStringContainsString('Reverse charge: VAT is payable by the recipient.', app(InvoicePdfRenderer::class)->html($storno));
    }

    public function test_a_free_form_credit_of_a_reverse_charge_sale_stays_at_zero_percent(): void
    {
        $original = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]), ['supply_kind' => 'service']);

        $note = Invoicing::creditNote($original, [['description' => 'Goodwill', 'gross' => 500]]);

        $this->assertSame([-500, 0, -500], [$note->subtotal_net, $note->tax_total, $note->total_gross]);
        $this->assertSame($original->meta['tax_notes'], $note->meta['tax_notes']);
    }

    /** A typo must not turn into a wrong VAT text, and must not cost a number. */
    public function test_an_unknown_supply_kind_is_refused_before_a_number_is_drawn(): void
    {
        try {
            Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->foreignBuyer()]), ['supply_kind' => 'services']);
            $this->fail('An unknown supply kind was accepted.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(now()->format('Y').'-00001', Invoicing::number());
        }
    }
}
