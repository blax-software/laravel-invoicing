<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\Services\InvoicePdfRenderer;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class InvoicePdfRendererTest extends TestCase
{
    public static function locales(): array
    {
        return [
            'en' => ['en', 'Invoice no.', 'Bill to', 'small business scheme'],
            'de' => ['de', 'Rechnungsnr.', 'Rechnungsempfänger', 'Kleinunternehmerregelung'],
            'pl' => ['pl', 'Nr faktury', 'Nabywca', 'małego przedsiębiorcy'],
        ];
    }

    #[DataProvider('locales')]
    public function test_html_is_localized_and_contains_number_and_note(string $locale, string $numberLabel, string $buyerLabel, string $noteFragment): void
    {
        config()->set('invoicing.tax_mode', 'small_business');

        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => $locale]);
        $html = app(InvoicePdfRenderer::class)->html($invoice);

        $this->assertStringContainsString($invoice->number, $html);
        $this->assertStringContainsString($numberLabel, $html);
        $this->assertStringContainsString($buyerLabel, $html);
        $this->assertStringContainsString($noteFragment, $html);
        $this->assertStringContainsString('Anna Kowalska', $html);
        $this->assertStringContainsString('ul. Długa 5', $html);
        $this->assertStringContainsString('Nirioci e.U.', $html);
        $this->assertStringContainsString('ATU12345678', $html);
        $this->assertStringContainsString('AT61 1904 3002 3457 3201', $html);
        $this->assertStringContainsString('lang="'.$locale.'"', $html);
    }

    public function test_the_register_number_is_printed_when_the_seller_has_one(): void
    {
        $html = fn () => app(InvoicePdfRenderer::class)->html(Invoicing::fromOrder(FakeOrder::typical()));

        $this->assertStringNotContainsString('Landesgericht', $html());

        config()->set('invoicing.seller.register', 'FN 123456a, Landesgericht Linz');
        $this->assertStringContainsString('FN 123456a, Landesgericht Linz', $html());
    }

    public static function localeCodes(): array
    {
        return ['en' => ['en'], 'de' => ['de'], 'pl' => ['pl']];
    }

    #[DataProvider('localeCodes')]
    public function test_pdf_renders_for_every_locale(string $locale): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => $locale, 'tax_mode' => 'small_business']);

        $pdf = app(InvoicePdfRenderer::class)->render($invoice);

        $this->assertStringStartsWith('%PDF-1.', $pdf);
        $this->assertGreaterThan(2000, strlen($pdf));
        $this->assertStringContainsString('DejaVu', $pdf, 'the embedded font must cover Polish diacritics');
    }

    public function test_vat_mode_shows_net_vat_and_gross_totals(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => 'en']);
        $html = app(InvoicePdfRenderer::class)->html($invoice);

        $this->assertStringContainsString('Subtotal (net)', $html);
        $this->assertStringContainsString('VAT 20 %', $html);
        $this->assertStringContainsString('€ 50.00', $html);
        $this->assertStringContainsString('€ 10.00', $html);
        $this->assertStringContainsString('€ 60.00', $html);
        $this->assertStringNotContainsString('small business scheme', $html);
    }

    public function test_small_business_mode_shows_gross_only_plus_note(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => 'de', 'tax_mode' => 'small_business']);
        $html = app(InvoicePdfRenderer::class)->html($invoice);

        $this->assertStringNotContainsString('Zwischensumme', $html);
        $this->assertStringContainsString('60,00 €', $html);
        $this->assertStringContainsString('Umsatzsteuerbefreit gemäß § 6 Abs. 1 Z 27 UStG', $html);
    }

    public function test_rendering_restores_the_app_locale(): void
    {
        app()->setLocale('en');
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => 'pl']);

        app(InvoicePdfRenderer::class)->html($invoice);

        $this->assertSame('en', app()->getLocale());
    }

    public function test_cancelled_invoices_are_marked(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => 'en']);
        Invoicing::cancel($invoice);

        $this->assertStringContainsString('CANCELLED', app(InvoicePdfRenderer::class)->html($invoice->fresh()));
    }

    public function test_logo_is_embedded_as_data_uri(): void
    {
        $png = sys_get_temp_dir().'/blax-invoicing-logo-'.getmypid().'.png';
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        config()->set('invoicing.seller.logo', $png);

        try {
            $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false]);
            $html = app(InvoicePdfRenderer::class)->html($invoice);

            $this->assertStringContainsString('data:image/png;base64,', $html);
        } finally {
            @unlink($png);
        }
    }

    public static function logos(): array
    {
        return [
            'jpg' => ['logo.jpg', 'data:image/jpeg;base64,'],
            'upper case jpeg' => ['LOGO.JPEG', 'data:image/jpeg;base64,'],
            'svg' => ['logo.svg', 'data:image/svg+xml;base64,'],
            'gif' => ['logo.gif', 'data:image/gif;base64,'],
            'not a picture' => ['logo.txt', null],
        ];
    }

    #[DataProvider('logos')]
    public function test_a_logo_is_embedded_by_its_file_type(string $name, ?string $prefix): void
    {
        $dir = sys_get_temp_dir().'/blax-invoicing-logo-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/{$name}", 'logo-bytes');

        try {
            config()->set('invoicing.seller.logo', "{$dir}/{$name}");
            $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['issue' => false]);
            $html = app(InvoicePdfRenderer::class)->html($invoice);
        } finally {
            unlink("{$dir}/{$name}");
            rmdir($dir);
        }

        if ($prefix === null) {
            $this->assertStringNotContainsString(base64_encode('logo-bytes'), $html);
            $this->assertStringNotContainsString('<img', $html);
        } else {
            $this->assertStringContainsString($prefix.base64_encode('logo-bytes'), $html);
        }
    }
}
