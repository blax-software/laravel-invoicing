<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Models\InvoiceSequence;
use Blax\Invoicing\Services\InvoiceNumberService;
use Blax\Invoicing\Tests\TestCase;
use Illuminate\Support\Facades\DB;

class InvoiceNumberServiceTest extends TestCase
{
    protected InvoiceNumberService $numbers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->numbers = app(InvoiceNumberService::class);
    }

    public function test_numbers_are_gapless_and_consecutive(): void
    {
        $this->assertSame('2026-00001', $this->numbers->next(2026));
        $this->assertSame('2026-00002', $this->numbers->next(2026));
        $this->assertSame('2026-00003', $this->numbers->next(2026));

        $this->assertSame(3, $this->numbers->current(2026));
    }

    public function test_sequence_restarts_on_year_rollover(): void
    {
        $this->numbers->next(2026);
        $this->numbers->next(2026);

        $this->assertSame('2027-00001', $this->numbers->next(2027));
        $this->assertSame('2026-00003', $this->numbers->next(2026));
    }

    public function test_two_sequential_transactions_get_consecutive_numbers(): void
    {
        $first = DB::transaction(fn () => $this->numbers->next(2026));
        $second = DB::transaction(fn () => $this->numbers->next(2026));

        $this->assertSame('2026-00001', $first);
        $this->assertSame('2026-00002', $second);
        $this->assertSame(2, InvoiceSequence::query()->whereKey(2026)->value('last'));
    }

    public function test_rolled_back_transaction_does_not_burn_a_number(): void
    {
        try {
            DB::transaction(function () {
                $this->numbers->next(2026);
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame('2026-00001', $this->numbers->next(2026));
    }

    public function test_format_honours_prefix_and_padding(): void
    {
        config()->set('invoicing.number.format', '{prefix}{year}/{seq:3}');
        config()->set('invoicing.number.prefix', 'RE-');

        $this->assertSame('RE-2026/007', $this->numbers->format(2026, 7));
        $this->assertSame('RE-2026/1234', $this->numbers->format(2026, 1234));

        config()->set('invoicing.number.format', '{seq}');
        $this->assertSame('42', $this->numbers->format(2026, 42));
    }

    public function test_default_year_is_the_current_one(): void
    {
        $year = now()->format('Y');

        $this->assertSame("{$year}-00001", $this->numbers->next());
    }
}
