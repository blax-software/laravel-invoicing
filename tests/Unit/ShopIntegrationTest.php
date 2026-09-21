<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\InvoicingServiceProvider;
use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Tests\TestCase;
use Blax\Shop\Enums\PurchaseStatus;
use Blax\Shop\Events\OrderPaid;
use Blax\Shop\Models\Cart;
use Blax\Shop\Models\Order;
use Blax\Shop\Models\Product;
use Blax\Shop\Models\ProductPurchase;
use Blax\Shop\ShopServiceProvider;
use Workbench\App\Models\User;

/**
 * Runs against a real laravel-shop Order (purchases through the cart,
 * billing_address JSON, OrderPaid → auto-issue). Skips when the package
 * is not installed.
 */
class ShopIntegrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        if (! class_exists(ShopServiceProvider::class)) {
            return [InvoicingServiceProvider::class];
        }

        return [InvoicingServiceProvider::class, ShopServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('invoicing.auto_issue', true);
        $app['config']->set('invoicing.tax_mode', 'small_business');
        $app['config']->set('shop.routes.enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(Order::class)) {
            $this->markTestSkipped('blax-software/laravel-shop is not installed.');
        }
    }

    protected function makeOrder(): Order
    {
        $user = User::factory()->create(['name' => 'Jan Nowak', 'email' => 'jan@example.com']);

        $cart = Cart::query()->create([
            'currency' => 'EUR',
            'customer_type' => $user->getMorphClass(),
            'customer_id' => $user->getKey(),
        ]);

        $ring = Product::query()->create(['name' => 'Silver ring', 'slug' => 'silver-ring', 'sku' => 'RING-1']);
        $chain = Product::query()->create(['name' => 'Gold necklace', 'slug' => 'gold-necklace', 'sku' => 'CHAIN-1']);

        foreach ([[$ring, 2, 2400], [$chain, 1, 3600]] as [$product, $qty, $amount]) {
            ProductPurchase::query()->create([
                'cart_id' => $cart->id,
                'purchasable_type' => $product->getMorphClass(),
                'purchasable_id' => $product->id,
                'purchaser_type' => $user->getMorphClass(),
                'purchaser_id' => $user->getKey(),
                'quantity' => $qty,
                'amount' => $amount,
                'amount_paid' => $amount,
                'status' => PurchaseStatus::COMPLETED,
            ]);
        }

        return Order::query()->create([
            'order_number' => 'ORD-SHOP-1',
            'cart_id' => $cart->id,
            'customer_type' => $user->getMorphClass(),
            'customer_id' => $user->getKey(),
            'currency' => 'EUR',
            'amount_subtotal' => 6000,
            'amount_shipping' => 490,
            'amount_total' => 6490,
            'billing_address' => [
                'name' => 'Jan Nowak',
                'email' => 'jan@example.com',
                'phone' => null,
                'line1' => 'ul. Prosta 1',
                'line2' => null,
                'postal_code' => '30-001',
                'city' => 'Kraków',
                'state' => null,
                'country' => 'PL',
                'uid' => null,
            ],
            'meta' => ['locale' => 'pl'],
        ]);
    }

    public function test_from_order_reads_purchases_billing_address_and_locale(): void
    {
        $order = $this->makeOrder();

        $invoice = Invoicing::fromOrder($order);

        $this->assertSame('pl', $invoice->locale);
        $this->assertSame($order->getMorphClass(), $invoice->invoiceable_type);
        $this->assertSame($order->id, $invoice->invoiceable_id);
        $this->assertTrue($invoice->invoiceable->is($order));
        $this->assertSame('ORD-SHOP-1', $invoice->meta['order_reference']);

        $this->assertCount(3, $invoice->lines);
        $this->assertSame('Silver ring', $invoice->lines[0]->description);
        $this->assertSame(2.0, $invoice->lines[0]->quantity);
        $this->assertSame(1200, $invoice->lines[0]->unit_net);
        $this->assertSame(2400, $invoice->lines[0]->line_gross);
        $this->assertSame('Gold necklace', $invoice->lines[1]->description);
        $this->assertSame('Wysyłka', $invoice->lines[2]->description);
        $this->assertSame(490, $invoice->lines[2]->line_gross);

        $this->assertSame(6490, $invoice->total_gross);
        $this->assertSame(0, $invoice->tax_total);

        $this->assertSame('Jan Nowak', $invoice->buyer['name']);
        $this->assertSame('Kraków', $invoice->buyer['city']);
        $this->assertSame('PL', $invoice->buyer['country']);

        $this->assertTrue($invoice->isIssued());
        $this->assertTrue($invoice->hasPdf());
    }

    public function test_order_paid_event_auto_issues_once(): void
    {
        $order = $this->makeOrder();

        OrderPaid::dispatch($order);
        OrderPaid::dispatch($order);

        $this->assertSame(1, Invoice::query()->count());

        $invoice = Invoicing::findForOrder($order);
        $this->assertNotNull($invoice);
        $this->assertTrue($invoice->isIssued());
        $this->assertNotNull($invoice->pdf_path);
    }

    public function test_vat_mode_on_a_shop_order_uses_gross_prices(): void
    {
        config()->set('invoicing.tax_mode', 'vat');
        config()->set('invoicing.vat.prices_include_tax', true);

        $invoice = Invoicing::fromOrder($this->makeOrder(), ['issue' => false, 'locale' => 'de']);

        $this->assertSame(6490, $invoice->total_gross);
        $this->assertSame(5408, $invoice->subtotal_net); // 2000 + 3000 + 408
        $this->assertSame(1082, $invoice->tax_total);
    }
}
