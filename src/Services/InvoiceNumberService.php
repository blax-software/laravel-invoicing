<?php

namespace Blax\Invoicing\Services;

use Blax\Invoicing\Models\InvoiceSequence;
use Blax\Invoicing\Support\InvoiceDate;
use Illuminate\Support\Facades\DB;

/**
 * Gapless, per-year invoice numbers.
 *
 * The counter lives in `invoice_sequences` (one row per year). `next()` runs
 * in a transaction and reads the row with `lockForUpdate()`, so concurrent
 * issuers queue on the row lock and always get consecutive numbers. Numbers
 * are never handed back — a cancelled invoice keeps its number.
 */
class InvoiceNumberService
{
    /**
     * Draw the next number for the year and return it formatted.
     *
     * Use `nextSequence()` when you also need the raw year/sequence pair.
     */
    public function next(?int $year = null): string
    {
        return $this->format(...$this->nextSequence($year));
    }

    /**
     * @return array{0:int,1:int} [year, sequence]
     */
    public function nextSequence(?int $year = null): array
    {
        $year ??= InvoiceDate::year();

        // Nested transactions are fine: callers that already hold a
        // transaction (issue()) just extend their lock scope.
        return DB::transaction(function () use ($year) {
            $model = $this->model();

            $model::query()->firstOrCreate(['year' => $year], ['last' => 0]);

            $row = $model::query()->whereKey($year)->lockForUpdate()->first();

            $sequence = $row->last + 1;
            $row->forceFill(['last' => $sequence])->save();

            return [$year, $sequence];
        });
    }

    /**
     * Render `config('invoicing.number.format')` for the given pair.
     * Placeholders: {prefix}, {year}, {seq}, {seq:N} (zero-padded).
     */
    public function format(int $year, int $sequence): string
    {
        $format = (string) config('invoicing.number.format', '{prefix}{year}-{seq:5}');
        $prefix = (string) config('invoicing.number.prefix', '');

        $out = preg_replace_callback(
            '/\{seq:(\d+)\}/',
            fn ($m) => str_pad((string) $sequence, (int) $m[1], '0', STR_PAD_LEFT),
            $format
        );

        return strtr($out, [
            '{prefix}' => $prefix,
            '{year}' => (string) $year,
            '{seq}' => (string) $sequence,
        ]);
    }

    /** The last sequence handed out for the year (0 if none). */
    public function current(?int $year = null): int
    {
        $year ??= InvoiceDate::year();

        return (int) ($this->model()::query()->whereKey($year)->value('last') ?? 0);
    }

    /** @return class-string<InvoiceSequence> */
    protected function model(): string
    {
        return config('invoicing.models.invoice_sequence', InvoiceSequence::class);
    }
}
