<?php

/**
 * The part of blax-software/laravel-accounting that this package talks to, for
 * machines where that package is not installed (it is not public). Loaded by
 * RegimeNotesTest only when the real classes are missing: with the package
 * installed the same tests run against it, which keeps this file honest.
 */

namespace Blax\Accounting\Exceptions {
    class AccountingException extends \RuntimeException {}
}

namespace Blax\Accounting {
    use InvalidArgumentException;

    final class Figures {}

    final class Period {}

    final class AssetRules {}

    final class InvoiceNote
    {
        public function __construct(
            public readonly string $code,
            public readonly string $text,
            public readonly string $language = 'en',
        ) {}
    }

    final class Booking
    {
        public const GOODS = 'goods';

        public const SERVICE = 'service';

        public function __construct(
            public readonly string $date,
            public readonly int $net,
            public readonly int $vat,
            public readonly string $category,
            public readonly string $country,
            public readonly ?string $counterpartyVatId = null,
            public readonly bool $reverseCharge = false,
            public readonly bool $nonTaxable = false,
            public readonly string $kind = self::SERVICE,
        ) {
            if (! in_array($kind, [self::GOODS, self::SERVICE], true)) {
                throw new InvalidArgumentException("Kind must be \"goods\" or \"service\", \"{$kind}\" given.");
            }
        }
    }

    interface TaxRegime
    {
        public function vatReturn(iterable $bookings, Period $period): Figures;

        public function salesList(iterable $bookings, Period $period): Figures;

        public function profitStatement(iterable $bookings, int $year): Figures;

        public function deadlines(int $year): array;

        public function invoiceNotes(Booking $sale, string $language = 'en'): array;

        public function assetRules(?int $year = null): AssetRules;
    }

    final class Accounting
    {
        /** @var array<string, callable(array): TaxRegime> */
        private static array $factories = [];

        public static function extend(string $country, callable $factory): void
        {
            self::$factories[$country] = $factory;
        }

        public static function has(string $country): bool
        {
            return isset(self::$factories[$country]);
        }

        public static function regime(string $country): TaxRegime
        {
            return (self::$factories[$country])([]);
        }

        public static function flush(): void
        {
            self::$factories = [];
        }
    }
}
