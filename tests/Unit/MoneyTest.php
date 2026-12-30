<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Support\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public static function displays(): array
    {
        return [
            'english' => [1234567, 'EUR', 'en', '€ 12,345.67'],
            'german' => [1234567, 'EUR', 'de', '12.345,67 €'],
            'polish zloty' => [1234567, 'PLN', 'pl', '12.345,67 zł'],
            'no locale' => [1200, 'EUR', null, '€ 12.00'],
            'lower case code' => [1200, 'usd', 'en', '$ 12.00'],
            'pound' => [1200, 'GBP', 'en', '£ 12.00'],
            'franc' => [1200, 'CHF', 'de', '12,00 CHF'],
            'a currency without a symbol' => [1200, 'sek', 'en', 'SEK 12.00'],
            'a single cent' => [1, 'EUR', 'de', '0,01 €'],
            'negative, english' => [-1250, 'EUR', 'en', '-€ 12.50'],
            'negative, german' => [-1250, 'EUR', 'de', '-12,50 €'],
        ];
    }

    #[DataProvider('displays')]
    public function test_amounts_are_shown_in_the_invoice_language(int $cents, string $currency, ?string $locale, string $expected): void
    {
        $this->assertSame($expected, Money::format($cents, $currency, $locale));
    }

    /** By hand: 12.00 gross at 20 % is 10.00 net; 9.99 / 1.2 = 8.325 rounds half up to 8.33. */
    public function test_net_from_gross_rounds_half_up_to_the_cent(): void
    {
        $this->assertSame(1000, Money::netFromGross(1200, 2000));
        $this->assertSame(833, Money::netFromGross(999, 2000));
        $this->assertSame(-833, Money::netFromGross(-999, 2000), 'a credit mirrors the sale');
        $this->assertSame(1200, Money::netFromGross(1200, 0));
    }

    /** By hand: 10 % of 0.05 is half a cent. */
    public function test_tax_on_net_rounds_half_up_to_the_cent(): void
    {
        $this->assertSame(200, Money::taxOnNet(1000, 2000));
        $this->assertSame(1, Money::taxOnNet(5, 1000));
        $this->assertSame(0, Money::taxOnNet(4, 1000));
        $this->assertSame(0, Money::taxOnNet(1000, 0));
    }

    public function test_quantities_lose_their_empty_decimals(): void
    {
        $this->assertSame('2', Money::quantity(2.0));
        $this->assertSame('10', Money::quantity(10.0));
        $this->assertSame('1.5', Money::quantity(1.5));
        $this->assertSame('0.125', Money::quantity(0.125));
        $this->assertSame('0', Money::quantity(0.0));
    }
}
