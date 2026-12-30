<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Listeners\IssueInvoiceOnOrderPaid;
use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\TestCase;
use Blax\Shop\Events\OrderPaid;
use Illuminate\Support\Facades\Event;

class AutoIssueListenerTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('invoicing.auto_issue', true);
    }

    public function test_listener_is_registered_on_order_paid_when_laravel_shop_is_installed(): void
    {
        if (! class_exists(OrderPaid::class)) {
            $this->markTestSkipped('blax-software/laravel-shop is not installed.');
        }

        $this->assertTrue(Event::hasListeners(OrderPaid::class));

        $listeners = collect(Event::getRawListeners()[OrderPaid::class] ?? [])
            ->map(fn ($l) => is_string($l) ? $l : (is_array($l) ? $l[0] : null));

        $this->assertContains(IssueInvoiceOnOrderPaid::class, $listeners->all());
    }

    public function test_listener_issues_exactly_one_invoice_per_order(): void
    {
        $order = FakeOrder::typical();
        $event = new class($order)
        {
            public function __construct(public object $order) {}
        };

        $listener = app(IssueInvoiceOnOrderPaid::class);

        $listener->handle($event);
        $listener->handle($event);

        $this->assertSame(1, Invoice::query()->count());
        $this->assertTrue(Invoice::query()->first()->isIssued());
    }

    public function test_cancelled_invoice_makes_room_for_a_new_one(): void
    {
        $order = FakeOrder::typical();
        $event = new class($order)
        {
            public function __construct(public object $order) {}
        };

        $listener = app(IssueInvoiceOnOrderPaid::class);
        $listener->handle($event);

        invoicing()->cancel(Invoice::query()->first(), 'wrong address');
        $listener->handle($event);

        $this->assertSame(2, Invoice::query()->count());
        $this->assertSame(1, Invoice::query()->issued()->count());
    }

    public function test_listener_respects_the_config_switch_at_handle_time(): void
    {
        config()->set('invoicing.auto_issue', false);

        app(IssueInvoiceOnOrderPaid::class)->handle((object) ['order' => FakeOrder::typical()]);

        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_an_event_without_an_order_is_ignored(): void
    {
        $listener = app(IssueInvoiceOnOrderPaid::class);

        $listener->handle(new \stdClass);
        $listener->handle((object) ['order' => 'ORD-1']);

        $this->assertSame(0, Invoice::query()->count());
    }
}
