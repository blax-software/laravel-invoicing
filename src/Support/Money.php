<?php

namespace Blax\Invoicing\Support;

/**
 * Integer-cent arithmetic and display formatting for the PDF.
 */
final class Money
{
    /** `€ 12.00`-style display, matching the shop's formatPrice. */
    public static function format(int $cents, string $currency = 'EUR', ?string $locale = null): string
    {
        $symbol = match (strtoupper($currency)) {
            'EUR' => '€',
            'USD' => '$',
            'GBP' => '£',
            'PLN' => 'zł',
            'CHF' => 'CHF',
            default => strtoupper($currency),
        };

        $negative = $cents < 0;
        $abs = abs($cents);

        [$decimal, $thousands] = match ($locale) {
            'de', 'pl' => [',', '.'],
            default => ['.', ','],
        };

        $amount = number_format($abs / 100, 2, $decimal, $thousands);

        // Polish and German put the symbol after the amount.
        $formatted = in_array($locale, ['de', 'pl'], true)
            ? "{$amount} {$symbol}"
            : "{$symbol} {$amount}";

        return ($negative ? '-' : '').$formatted;
    }

    /** Round half up to whole cents. */
    public static function round(float $value): int
    {
        return (int) round($value, 0, PHP_ROUND_HALF_UP);
    }

    /** Net share of a gross amount at `$rateBp` basis points. */
    public static function netFromGross(int $gross, int $rateBp): int
    {
        if ($rateBp <= 0) {
            return $gross;
        }

        return self::round($gross * 10000 / (10000 + $rateBp));
    }

    /** Tax on a net amount at `$rateBp` basis points. */
    public static function taxOnNet(int $net, int $rateBp): int
    {
        if ($rateBp <= 0) {
            return 0;
        }

        return self::round($net * $rateBp / 10000);
    }

    /** Quantity for display: `2` or `1.5`, never `1.000`. */
    public static function quantity(float $quantity): string
    {
        $s = rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');

        return $s === '' ? '0' : $s;
    }
}
