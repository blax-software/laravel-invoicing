<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Enums\InvoiceKind;
use Blax\Invoicing\Enums\InvoiceStatus;
use Blax\Invoicing\Events\InvoiceIssued;
use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Services\InvoicePdfRenderer;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\TestCase;
use Illuminate\Support\Facades\Event;

/**
 * Credit notes and storno invoices: issued invoices stay untouched, a
 * correction is a new document with its own gapless number.
 */
class InvoiceCorrectionTest extends TestCase
{
    protected function issued(array $order = [], array $options = []): Invoice
    {
        return Invoicing::fromOrder(FakeOrder::typical($order), $options);
    }

    // ─── storno ──────────────────────────────────────────────────

    public function test_storno_negates_every_line_and_links_the_original(): void
    {
        $original = $this->issued();

        $storno = Invoicing::storno($original, 'wrong address');

        $this->assertSame(InvoiceKind::Storno, $storno->kind);
        $this->assertTrue($storno->isStorno());
        $this->assertTrue($storno->isCorrection());
        $this->assertSame(InvoiceStatus::Issued, $storno->status);
        $this->assertSame($original->getKey(), $storno->corrects_id);
        $this->assertTrue($storno->corrects->is($original));
        $this->assertSame(now()->format('Y').'-00002', $storno->number, 'same gapless series as invoices');

        $this->assertSame(-$original->subtotal_net, $storno->subtotal_net);
        $this->assertSame(-$original->tax_total, $storno->tax_total);
        $this->assertSame(-$original->total_gross, $storno->total_gross);
        $this->assertCount(2, $storno->lines);
        $this->assertSame(-2.0, $storno->lines[0]->quantity);
        $this->assertSame($original->lines[0]->unit_net, $storno->lines[0]->unit_net);
        $this->assertSame(-$original->lines[0]->line_gross, $storno->lines[0]->line_gross);

        $this->assertNull($storno->due_at, 'a storno is not payable');
        $this->assertSame('wrong address', $storno->meta['reason']);
        $this->assertSame($original->number, $storno->meta['corrects_number']);
        $this->assertEquals($original->seller, $storno->seller);
        $this->assertEquals($original->buyer, $storno->buyer);
    }

    public function test_the_original_stays_issued_and_unchanged(): void
    {
        $original = $this->issued();
        $before = $original->fresh()->only(['number', 'status', 'total_gross', 'subtotal_net', 'tax_total', 'meta']);

        Invoicing::storno($original);

        $this->assertEquals($before, $original->fresh()->only(['number', 'status', 'total_gross', 'subtotal_net', 'tax_total', 'meta']));
        $this->assertTrue($original->fresh()->isStornoed());
        $this->assertSame(0, $original->fresh()->creditableGross());
        $this->assertSame([$original->fresh()->corrections->first()->getKey()], $original->fresh()->corrections->modelKeys());
    }

    public function test_an_invoice_can_only_be_stornoed_once(): void
    {
        $original = $this->issued();
        Invoicing::storno($original);

        $this->expectException(\LogicException::class);

        Invoicing::storno($original);
    }

    public function test_only_issued_normal_invoices_can_be_corrected(): void
    {
        $draft = $this->issued([], ['issue' => false]);

        try {
            Invoicing::storno($draft);
            $this->fail('a draft cannot be stornoed');
        } catch (\LogicException) {
            $this->assertTrue(true);
        }

        $storno = Invoicing::storno($this->issued());

        try {
            Invoicing::storno($storno);
            $this->fail('a storno cannot be stornoed');
        } catch (\LogicException) {
            $this->assertTrue(true);
        }

        $this->expectException(\LogicException::class);
        Invoicing::creditNote($storno, [['description' => 'x', 'net' => 100]]);
    }

    public function test_storno_is_refused_once_a_credit_note_exists(): void
    {
        $original = $this->issued();
        Invoicing::creditNote($original, [['description' => 'Goodwill', 'gross' => 500]]);

        $this->expectException(\LogicException::class);

        Invoicing::storno($original);
    }

    public function test_storno_fires_invoice_issued_and_can_stay_a_draft(): void
    {
        $original = $this->issued();

        Event::fake([InvoiceIssued::class]);

        $draft = Invoicing::storno($original, null, ['issue' => false]);

        $this->assertSame(InvoiceStatus::Draft, $draft->status);
        $this->assertNull($draft->number);
        Event::assertNotDispatched(InvoiceIssued::class);

        $issued = Invoicing::issue($draft);

        $this->assertSame(now()->format('Y').'-00002', $issued->number);
        $this->assertNull($issued->due_at);
        Event::assertDispatched(InvoiceIssued::class, fn ($e) => $e->invoice->isStorno());
    }

    public function test_storno_in_small_business_mode_keeps_zero_tax_and_the_note(): void
    {
        config()->set('invoicing.tax_mode', 'small_business');
        $original = $this->issued([], ['locale' => 'de']);

        $storno = Invoicing::storno($original);

        $this->assertTrue($storno->isSmallBusiness());
        $this->assertSame(-6000, $storno->total_gross);
        $this->assertSame(0, $storno->tax_total);
        $this->assertSame($original->meta['small_business_note'], $storno->meta['small_business_note']);
    }

    // ─── credit notes ────────────────────────────────────────────

    public function test_credit_note_by_line_and_quantity(): void
    {
        $original = $this->issued();
        $ring = $original->lines[0]; // 2 x 12.00 gross

        $note = Invoicing::creditNote($original, [['line' => $ring->getKey(), 'quantity' => 1]], 'one ring returned');

        $this->assertSame(InvoiceKind::CreditNote, $note->kind);
        $this->assertSame(-1.0, $note->lines[0]->quantity);
        $this->assertSame(-1000, $note->lines[0]->line_net);
        $this->assertSame(-200, $note->lines[0]->line_tax);
        $this->assertSame(-1200, $note->total_gross);
        $this->assertSame(1000, $note->lines[0]->unit_net);
        $this->assertSame($ring->getKey(), $note->lines[0]->meta['corrects_line']);
        $this->assertSame(4800, $original->fresh()->creditableGross());
        $this->assertSame(1200, $original->fresh()->creditedGross());
        $this->assertFalse($original->fresh()->isStornoed());
    }

    public function test_credit_note_without_quantity_takes_what_is_left_of_the_line(): void
    {
        $original = $this->issued();
        $ring = $original->lines[0];

        Invoicing::creditNote($original, [['line' => $ring->getKey(), 'quantity' => 1]]);
        $rest = Invoicing::creditNote($original, [['line' => $ring->getKey()]]);

        $this->assertSame(-1.0, $rest->lines[0]->quantity);
        $this->assertSame(-1200, $rest->total_gross);

        $this->expectException(\LogicException::class);
        Invoicing::creditNote($original, [['line' => $ring->getKey(), 'quantity' => 1]]);
    }

    public function test_closing_a_line_takes_the_exact_remainder_so_credits_add_up(): void
    {
        // 1001 gross for 2 pieces: the unit net (417) times 2 would not equal the line net.
        $original = $this->issued(['items' => [['name' => 'Odd', 'quantity' => 2, 'amount' => 1001]]]);
        $line = $original->lines[0];

        $first = Invoicing::creditNote($original, [['line' => $line->getKey(), 'quantity' => 1]]);
        $second = Invoicing::creditNote($original, [['line' => $line->getKey(), 'quantity' => 1]]);

        $this->assertSame(-$original->total_gross, $first->total_gross + $second->total_gross);
        $this->assertSame(-$line->line_net, $first->lines[0]->line_net + $second->lines[0]->line_net);
        $this->assertSame(0, $original->fresh()->creditableGross());
    }

    public function test_free_form_credit_with_gross_and_with_net(): void
    {
        $original = $this->issued();

        $gross = Invoicing::creditNote($original, [['description' => 'Goodwill', 'gross' => 1200]]);
        $net = Invoicing::creditNote($original, [['description' => 'Shipping refund', 'net' => 1000, 'tax_rate' => 1000]]);

        $this->assertSame(-1000, $gross->lines[0]->line_net);
        $this->assertSame(-200, $gross->lines[0]->line_tax);
        $this->assertSame(2000, $gross->lines[0]->tax_rate);
        $this->assertSame(-1200, $gross->total_gross);

        $this->assertSame(-1000, $net->lines[0]->line_net);
        $this->assertSame(-100, $net->lines[0]->line_tax);
        $this->assertSame(1000, $net->lines[0]->tax_rate);
        $this->assertSame(-1100, $net->total_gross);
    }

    public function test_corrections_can_never_credit_more_than_the_invoice(): void
    {
        $original = $this->issued(); // 6000 gross
        Invoicing::creditNote($original, [['description' => 'Most of it', 'gross' => 5500]]);

        try {
            Invoicing::creditNote($original, [['description' => 'Too much', 'gross' => 501]]);
            $this->fail('501 > 500 left');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('500 cents left', $e->getMessage());
        }

        $last = Invoicing::creditNote($original, [['description' => 'Rest', 'gross' => 500]]);

        $this->assertSame(-500, $last->total_gross);
        $this->assertSame(0, $original->fresh()->creditableGross());
    }

    public function test_a_cancelled_draft_correction_frees_its_amount(): void
    {
        $original = $this->issued();
        $draft = Invoicing::creditNote($original, [['description' => 'Hold', 'gross' => 6000]], null, ['issue' => false]);

        $this->assertSame(0, $original->fresh()->creditableGross(), 'drafts reserve their amount');

        Invoicing::cancel($draft);

        $this->assertSame(6000, $original->fresh()->creditableGross());
    }

    public function test_credit_note_input_is_validated(): void
    {
        $original = $this->issued();

        foreach ([
            [],
            [['line' => 'not-a-line']],
            [['description' => 'No amount']],
            [['description' => 'Negative', 'net' => -5]],
        ] as $lines) {
            try {
                Invoicing::creditNote($original, $lines);
                $this->fail('expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    // ─── lookups and rendering ───────────────────────────────────

    public function test_find_for_order_ignores_corrections(): void
    {
        $order = FakeOrder::typical();
        $original = Invoicing::fromOrder($order);
        $storno = Invoicing::storno($original);

        $found = Invoicing::findForOrder($order);

        $this->assertTrue($found->is($original));
        $this->assertFalse($found->is($storno));
        $this->assertSame(1, Invoice::query()->invoicesOnly()->count());
    }

    public function test_the_pdf_names_the_document_and_the_corrected_invoice(): void
    {
        $original = $this->issued([], ['locale' => 'de']);
        $storno = Invoicing::storno($original, 'Doppelt bestellt');
        $note = Invoicing::creditNote($this->issued(), [['description' => 'Kulanz', 'gross' => 100]], null, ['locale' => 'pl']);

        $html = app(InvoicePdfRenderer::class)->html($storno);

        $this->assertStringContainsString('Stornorechnung', $html);
        $this->assertStringContainsString('Korrigiert Rechnung', $html);
        $this->assertStringContainsString($original->number, $html);
        $this->assertStringContainsString('Doppelt bestellt', $html);
        $this->assertStringNotContainsString('Vielen Dank', $html);
        $this->assertStringNotContainsString('Bitte überweise', $html);

        $this->assertStringContainsString('Faktura korygująca', app(InvoicePdfRenderer::class)->html($note));
        $this->assertTrue($storno->hasPdf());
        $this->assertStringStartsWith('%PDF-', Invoicing::render($storno));
    }

    public function test_a_normal_invoice_pdf_is_unchanged(): void
    {
        $html = app(InvoicePdfRenderer::class)->html($this->issued([], ['locale' => 'de']));

        $this->assertStringContainsString('Rechnung', $html);
        $this->assertStringContainsString('Vielen Dank für deine Bestellung', $html);
        $this->assertStringNotContainsString('Korrigiert', $html);
    }

    public function test_a_line_cannot_be_credited_by_nothing_or_once_more(): void
    {
        $invoice = Invoicing::fromOrder(FakeOrder::typical());
        $line = $invoice->lines[0]->id;
        Invoicing::creditNote($invoice, [['line' => $line]]);
        $before = Invoice::query()->count();

        foreach ([['line' => $invoice->lines[1]->id, 'quantity' => 0], ['line' => $invoice->lines[1]->id, 'quantity' => -1], ['line' => $line]] as $request) {
            try {
                Invoicing::creditNote($invoice, [$request]);
                $this->fail('credited: '.json_encode($request));
            } catch (\InvalidArgumentException) {
                $this->assertSame($before, Invoice::query()->count());
            }
        }
    }

    public function test_a_free_form_credit_of_a_small_business_invoice_carries_no_vat(): void
    {
        config()->set('invoicing.tax_mode', 'small_business');
        $invoice = Invoicing::fromOrder(FakeOrder::typical());

        $note = Invoicing::creditNote($invoice, [['description' => 'Goodwill', 'gross' => 500, 'tax_rate' => 2000]]);

        $this->assertTrue($note->isCreditNote());
        $this->assertFalse($invoice->isCreditNote());
        $this->assertSame([-500, 0, -500], [$note->subtotal_net, $note->tax_total, $note->total_gross]);
        $this->assertSame($invoice->meta['small_business_note'], $note->meta['small_business_note']);
    }
}
