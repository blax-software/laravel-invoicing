<?php

namespace Blax\Invoicing\Tests\Fixtures;

use Blax\Accounting\AssetRules;
use Blax\Accounting\Booking;
use Blax\Accounting\Exceptions\AccountingException;
use Blax\Accounting\Figures;
use Blax\Accounting\InvoiceNote;
use Blax\Accounting\Period;
use Blax\Accounting\TaxRegime;

/**
 * Home country AT. A foreign sale with a VAT id is VAT-free: a service is
 * reverse charge, goods are an intra-community supply. Everything else the
 * contract asks for is out of scope here.
 */
class StubRegime implements TaxRegime
{
    public static int $calls = 0;

    public static bool $broken = false;

    public function invoiceNotes(Booking $sale, string $language = 'en'): array
    {
        static::$calls++;

        if (static::$broken) {
            throw new class('not ready yet') extends AccountingException {};
        }

        if ($sale->country === 'AT' || $sale->counterpartyVatId === null) {
            return [];
        }

        $de = $language === 'de';

        return $sale->kind === Booking::SERVICE
            ? [new InvoiceNote('reverse-charge', $de ? 'Reverse Charge: Die Steuerschuld geht auf den Leistungsempfänger über.' : 'Reverse charge: VAT is payable by the recipient.', $language)]
            : [new InvoiceNote('intra-community-supply', $de ? 'Steuerfreie innergemeinschaftliche Lieferung.' : 'VAT-exempt intra-community supply.', $language)];
    }

    public function vatReturn(iterable $bookings, Period $period): Figures
    {
        throw new \LogicException('not used');
    }

    public function salesList(iterable $bookings, Period $period): Figures
    {
        throw new \LogicException('not used');
    }

    public function profitStatement(iterable $bookings, int $year): Figures
    {
        throw new \LogicException('not used');
    }

    public function deadlines(int $year): array
    {
        return [];
    }

    public function assetRules(?int $year = null): AssetRules
    {
        throw new \LogicException('not used');
    }
}
