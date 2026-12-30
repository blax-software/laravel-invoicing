<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\Support\OrderReader;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\TestCase;
use Illuminate\Support\Fluent;
use Workbench\App\Models\User;

class OrderReaderTest extends TestCase
{
    private function items(array $items): array
    {
        return (new OrderReader((object) ['items' => $items]))->items()->all();
    }

    public function test_it_hands_back_the_order_and_knows_models(): void
    {
        $order = FakeOrder::typical();
        $user = new User;

        $this->assertSame($order, (new OrderReader($order))->order());
        $this->assertFalse((new OrderReader($order))->isModel());
        $this->assertTrue((new OrderReader($user))->isModel());
    }

    public function test_the_total_is_read_in_cents_or_unknown(): void
    {
        $this->assertSame(6000, (new OrderReader(FakeOrder::typical()))->amountTotal());
        $this->assertNull((new OrderReader(new \stdClass))->amountTotal());
    }

    public function test_an_order_without_items_has_no_lines(): void
    {
        $this->assertCount(0, (new OrderReader(new \stdClass))->items());
        $this->assertCount(0, (new OrderReader(new User))->items());
    }

    /** By hand: 2 x 12.00 = 24.00; 1.5 x 9.99 = 14.985, half up 14.99. */
    public function test_a_unit_price_is_multiplied_by_the_quantity(): void
    {
        $items = $this->items([
            ['name' => 'Ring', 'quantity' => 2, 'unit_price' => 1200],
            ['name' => 'Hours', 'quantity' => 1.5, 'unit_net' => 999],
            ['name' => 'Box', 'price' => 300],
            ['name' => 'Gift', 'quantity' => 3],
        ]);

        $this->assertSame([2400, 1499, 300, 0], array_column($items, 'amount'));
        $this->assertSame([2.0, 1.5, 1.0, 3.0], array_column($items, 'quantity'));
    }

    public function test_the_line_amount_wins_over_the_unit_price(): void
    {
        $this->assertSame(2000, $this->items([['name' => 'Ring', 'quantity' => 2, 'unit_price' => 1200, 'amount' => 2000]])[0]['amount']);
    }

    public function test_an_item_without_a_name_is_numbered(): void
    {
        $items = $this->items([['name' => 'Ring', 'amount' => 1], ['amount' => 2], ['name' => '', 'title' => 'Titled', 'amount' => 3]]);

        $this->assertSame(['Ring', 'Item 2', 'Titled'], array_column($items, 'description'));
    }

    public function test_a_translated_product_name_follows_the_locale_and_carries_its_price_name(): void
    {
        $name = ['en' => 'Course', 'de' => 'Kurs'];

        app()->setLocale('de');
        $this->assertSame('Kurs – Monatlich', $this->items([new PurchaseLine($name, 'Monatlich')])[0]['description']);
        $this->assertSame('Kurs', $this->items([new PurchaseLine($name, null)])[0]['description']);

        app()->setLocale('pl');
        $this->assertSame('Course', $this->items([new PurchaseLine($name, null)])[0]['description'], 'first translation when the locale has none');
    }

    public function test_an_array_like_order_with_arrayable_parts_becomes_an_invoice(): void
    {
        $order = new \ArrayObject([
            'order_number' => 'A-1',
            'currency' => 'eur',
            'billing_address' => new Fluent(['first_name' => 'Anna', 'last_name' => 'Kowalska', 'zip' => '1010', 'country_code' => 'AT']),
            'items' => [new Fluent(['name' => 'Ring', 'quantity' => 2, 'amount' => 2400])],
        ]);

        $invoice = Invoicing::fromOrder($order);

        $this->assertSame('EUR', $invoice->currency);
        $this->assertSame('Anna Kowalska', $invoice->buyer['name']);
        $this->assertSame('1010', $invoice->buyer['postal_code']);
        $this->assertSame('AT', $invoice->buyer['country']);
        $this->assertSame([2000, 400, 2400], [$invoice->subtotal_net, $invoice->tax_total, $invoice->total_gross]);
        $this->assertTrue(Invoicing::findForOrder($order)->is($invoice));
    }
}

/** What a shop purchase looks like: the name sits on the purchasable, the plan on the price. */
class PurchaseLine
{
    public int $id = 1;

    public int $quantity = 1;

    public int $amount = 1000;

    public object $purchasable;

    public ?object $price;

    public function __construct(array $name, ?string $price)
    {
        $this->purchasable = (object) ['name' => $name];
        $this->price = $price === null ? null : (object) ['name' => $price];
    }

    public function purchasable(): object
    {
        return $this->purchasable;
    }

    public function price(): ?object
    {
        return $this->price;
    }
}
