<?php

namespace Blax\Invoicing\Support;

use Blax\Accounting\Accounting;
use Blax\Accounting\Booking;
use Blax\Accounting\Exceptions\AccountingException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Asks the tax regime of laravel-accounting (when installed) whether a sale
 * is VAT-free and which legal sentences the invoice needs.
 *
 * Contract reading: a regime returns notes only for sales that carry no VAT
 * (reverse charge, intra-community supply, export), so any note means the
 * lines are written at 0 %. An empty list, no laravel-accounting, no regime
 * for the country or a regime that is not ready yet all leave the invoice as
 * it would be without this class: issuing never fails because of it.
 */
final class RegimeNotes
{
    /**
     * @param  array<int, array<string, mixed>>  $lines  lines as built at the standard rates
     * @param  array<string, mixed>  $seller
     * @param  array<string, mixed>  $buyer
     * @param  array<string, mixed>  $options  `regime`, `supply_kind`
     * @return list<array{code:string, text:string}>
     */
    public static function for(array $lines, array $seller, array $buyer, string $locale, Carbon $date, array $options = []): array
    {
        $config = (array) config('invoicing.regime', []);

        if (! ($config['enabled'] ?? true) || ! class_exists(Accounting::class)) {
            return [];
        }

        $country = strtoupper((string) ($options['regime'] ?? $config['country'] ?? $seller['country'] ?? ''));

        if (! preg_match('/^[A-Z]{2}$/', $country) || ! Accounting::has($country)) {
            return [];
        }

        $buyerCountry = strtoupper((string) ($buyer['country'] ?? ''));
        $buyerCountry = preg_match('/^[A-Z]{2}$/', $buyerCountry) ? $buyerCountry : $country;

        try {
            $sale = new Booking(
                date: $date->toDateString(),
                net: (int) array_sum(array_column($lines, 'line_net')),
                vat: (int) array_sum(array_column($lines, 'line_tax')),
                category: 'sale',
                country: $buyerCountry,
                counterpartyVatId: ($buyer['uid'] ?? null) ?: null,
                kind: (string) ($options['supply_kind'] ?? $config['supply_kind'] ?? Booking::GOODS),
            );

            $notes = Accounting::regime($country)->invoiceNotes($sale, $locale);
        } catch (AccountingException $e) {
            Log::warning("Invoicing: regime {$country} gave no invoice notes: {$e->getMessage()}");

            return [];
        }

        return array_values(array_map(
            fn ($note) => ['code' => $note->code, 'text' => $note->text],
            $notes
        ));
    }
}
