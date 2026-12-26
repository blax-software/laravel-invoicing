<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Accounting\Accounting;
use Blax\Accounting\AccountingServiceProvider;
use Blax\Accounting\Austria\AustriaRegime;
use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\Services\InvoicePdfRenderer;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\TestCase;

/**
 * The same path as RegimeNotesTest, against the real Austrian regime of
 * laravel-accounting (0.2 and later) instead of a stub: the provider registers
 * AT, the regime picks the sentence, the invoice prints it in the invoice language.
 */
class AustrianRegimeNotesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(AustriaRegime::class)) {
            $this->markTestSkipped('blax-software/laravel-accounting 0.2 or later (with the Austrian regime) is not installed.');
        }

        Accounting::flush();
        (new AccountingServiceProvider($this->app))->register();
    }

    protected function tearDown(): void
    {
        if (class_exists(Accounting::class)) {
            Accounting::flush();
        }

        parent::tearDown();
    }

    protected function buyer(array $overrides = []): array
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

    public function test_the_provider_registers_the_austrian_regime(): void
    {
        $this->assertInstanceOf(AustriaRegime::class, Accounting::regime('AT'));
    }

    public function test_a_reverse_charge_sale_prints_its_sentence_in_german(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->buyer()]), ['locale' => 'de', 'supply_kind' => 'service']);

        $this->assertSame('reverse-charge', $invoice->meta['tax_notes'][0]['code']);
        $this->assertSame(0, $invoice->tax_total);
        $this->assertSame(6000, $invoice->total_gross);
        foreach ($invoice->lines as $line) {
            $this->assertSame(0, $line->tax_rate);
        }

        $html = app(InvoicePdfRenderer::class)->html($invoice);
        $this->assertStringContainsString('Reverse Charge: Die Steuerschuld geht auf den Leistungsempfänger über (Art. 196 MwSt-Richtlinie).', $html);
        $this->assertStringContainsString('DE123456789', $html);
    }

    public function test_a_reverse_charge_sale_prints_its_sentence_in_english(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->buyer()]), ['locale' => 'en', 'supply_kind' => 'service']);

        $this->assertSame('reverse-charge', $invoice->meta['tax_notes'][0]['code']);
        $this->assertStringContainsString(
            'Reverse charge: VAT is payable by the recipient (Article 196 of the VAT Directive).',
            app(InvoicePdfRenderer::class)->html($invoice)
        );
    }

    public function test_eu_goods_are_an_intra_community_supply(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->buyer()]), ['locale' => 'de']);

        $this->assertSame('intra-community-supply', $invoice->meta['tax_notes'][0]['code']);
        $this->assertSame(0, $invoice->tax_total);
        $this->assertStringContainsString('Steuerfreie innergemeinschaftliche Lieferung gemäß Art. 6 Abs. 1 UStG', app(InvoicePdfRenderer::class)->html($invoice));
    }

    public function test_goods_to_a_non_eu_country_are_an_export(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->buyer(['country' => 'CH', 'uid' => null])]), ['locale' => 'en']);

        $this->assertSame('export', $invoice->meta['tax_notes'][0]['code']);
        $this->assertSame(0, $invoice->tax_total);
        $this->assertStringContainsString('VAT-exempt export under § 7 of the Austrian VAT Act.', app(InvoicePdfRenderer::class)->html($invoice));
    }

    public function test_domestic_and_private_eu_buyers_keep_the_normal_vat(): void
    {
        $domestic = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->buyer(['country' => 'AT', 'uid' => 'ATU87654321'])]), ['supply_kind' => 'service']);
        $private = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->buyer(['uid' => null])]), ['supply_kind' => 'service']);

        foreach ([$domestic, $private] as $invoice) {
            $this->assertSame(2000, $invoice->lines[0]->tax_rate);
            $this->assertSame(1000, $invoice->tax_total);
            $this->assertArrayNotHasKey('tax_notes', $invoice->meta);
        }
    }

    public function test_a_storno_of_a_reverse_charge_sale_keeps_the_sentence(): void
    {
        $original = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->buyer()]), ['locale' => 'de', 'supply_kind' => 'service']);
        $storno = Invoicing::storno($original);

        $this->assertSame(-6000, $storno->total_gross);
        $this->assertSame($original->meta['tax_notes'], $storno->meta['tax_notes']);
        $this->assertStringContainsString('Reverse Charge: Die Steuerschuld geht auf den Leistungsempfänger über', app(InvoicePdfRenderer::class)->html($storno));
    }

    public function test_an_invoice_dated_before_the_first_data_year_is_still_issued(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(['billing_address' => $this->buyer()]), ['supply_kind' => 'service', 'service_date' => '2024-06-01']);

        $this->assertSame(2000, $invoice->lines[0]->tax_rate);
        $this->assertArrayNotHasKey('tax_notes', $invoice->meta);
    }
}
