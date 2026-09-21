<?php

namespace Blax\Invoicing\Tests\Fixtures;

use Illuminate\Support\Str;

/**
 * Minimal order-like object so the suite runs without laravel-shop.
 * Mirrors the attributes InvoiceService reads from a shop Order.
 */
class FakeOrder
{
    public string $id;

    public string $order_number;

    public string $currency = 'EUR';

    public int $amount_subtotal = 0;

    public int $amount_discount = 0;

    public int $amount_shipping = 0;

    public int $amount_tax = 0;

    public int $amount_total = 0;

    /** array|object|string|null — the shop persists JSON, the cast hands back an object */
    public mixed $billing_address = null;

    public mixed $customer = null;

    public ?string $locale = null;

    public ?array $meta = null;

    /** @var array<int, array<string, mixed>> */
    public array $items = [];

    public function __construct(array $attributes = [])
    {
        $this->id = $attributes['id'] ?? (string) Str::uuid();
        $this->order_number = $attributes['order_number'] ?? 'ORD-'.random_int(1000, 9999);

        foreach ($attributes as $key => $value) {
            if (property_exists($this, $key)) {
                $this->{$key} = $value;
            }
        }
    }

    public static function typical(array $overrides = []): self
    {
        return new self(array_merge([
            'order_number' => 'ORD-20260921-0001',
            'currency' => 'EUR',
            'amount_subtotal' => 6000,
            'amount_shipping' => 0,
            'amount_discount' => 0,
            'amount_tax' => 0,
            'amount_total' => 6000,
            'billing_address' => [
                'name' => 'Anna Kowalska',
                'email' => 'anna@example.com',
                'phone' => '+48 600 000 000',
                'line1' => 'ul. Długa 5',
                'line2' => 'm. 3',
                'postal_code' => '00-001',
                'city' => 'Warszawa',
                'state' => null,
                'country' => 'PL',
                'uid' => null,
            ],
            'items' => [
                ['name' => 'Silver ring', 'quantity' => 2, 'amount' => 2400],
                ['name' => 'Gold necklace', 'quantity' => 1, 'amount' => 3600],
            ],
        ], $overrides));
    }
}
