<?php

namespace Blax\Invoicing\Support;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Reads the pieces InvoiceService needs from an "order-like" object.
 *
 * Understands, in this order:
 *  - a laravel-shop `Order` (`purchases()` / `directPurchases()` relation,
 *    `billing_address` JSON snapshot, `customer` morph, `amount_*` columns),
 *  - any object or array exposing `items` (each item: `name`/`description`,
 *    `quantity`, `unit_price`/`unit_net` or `amount`, optional `tax_rate`),
 *    plus `billing_address`, `customer`, `currency`, `amount_shipping`,
 *    `amount_discount`, `locale`.
 *
 * Every accessor is null-safe so a minimal test double works too.
 */
class OrderReader
{
    public function __construct(protected object $order) {}

    public function order(): object
    {
        return $this->order;
    }

    public function isModel(): bool
    {
        return $this->order instanceof Model;
    }

    public function id(): ?string
    {
        $id = $this->get('id') ?? $this->get('order_number');

        return $id === null ? null : (string) $id;
    }

    public function reference(): ?string
    {
        $ref = $this->get('order_number') ?? $this->get('number') ?? $this->get('reference') ?? $this->get('id');

        return $ref === null ? null : (string) $ref;
    }

    public function currency(): string
    {
        return strtoupper((string) ($this->get('currency') ?: 'EUR'));
    }

    public function locale(): ?string
    {
        $locale = $this->get('locale');

        if (! $locale) {
            $meta = $this->toArray($this->get('meta'));
            $locale = $meta['locale'] ?? null;
        }

        if (! $locale) {
            $customer = $this->get('customer');
            $locale = is_object($customer) || is_array($customer) ? Arr::get($this->toArray($customer), 'locale') : null;
        }

        return $locale ? (string) $locale : null;
    }

    public function amountShipping(): int
    {
        return (int) ($this->get('amount_shipping') ?? 0);
    }

    public function amountDiscount(): int
    {
        return (int) ($this->get('amount_discount') ?? 0);
    }

    public function amountSubtotal(): ?int
    {
        $v = $this->get('amount_subtotal');

        return $v === null ? null : (int) $v;
    }

    public function amountTax(): ?int
    {
        $v = $this->get('amount_tax');

        return $v === null ? null : (int) $v;
    }

    public function amountTotal(): ?int
    {
        $v = $this->get('amount_total');

        return $v === null ? null : (int) $v;
    }

    /**
     * Buyer snapshot: billing_address JSON first, customer model second.
     *
     * @return array{name:?string,email:?string,phone:?string,line1:?string,line2:?string,postal_code:?string,city:?string,state:?string,country:?string,uid:?string}
     */
    public function buyer(): array
    {
        $billing = $this->toArray($this->get('billing_address'));
        $customer = $this->toArray($this->get('customer'));

        $name = $billing['name']
            ?? trim(($billing['first_name'] ?? '').' '.($billing['last_name'] ?? ''))
            ?: null;

        if (! $name) {
            $name = $customer['name']
                ?? trim(($customer['first_name'] ?? '').' '.($customer['last_name'] ?? ''))
                ?: null;
        }

        return [
            'name' => $name ?: null,
            'email' => $billing['email'] ?? $customer['email'] ?? null,
            'phone' => $billing['phone'] ?? $customer['phone'] ?? null,
            'line1' => $billing['line1'] ?? $billing['street'] ?? $billing['address'] ?? null,
            'line2' => $billing['line2'] ?? null,
            'postal_code' => $billing['postal_code'] ?? $billing['zip'] ?? null,
            'city' => $billing['city'] ?? null,
            'state' => $billing['state'] ?? null,
            'country' => $billing['country'] ?? $billing['country_code'] ?? null,
            'uid' => $billing['uid'] ?? $billing['vat_id'] ?? $customer['uid'] ?? null,
        ];
    }

    /**
     * Raw line items, each normalised to:
     *   ['description' => string, 'quantity' => float, 'amount' => int (line total, cents), 'tax_rate' => ?int, 'meta' => array]
     *
     * `amount` is what the customer was charged for the whole line — whether
     * that is net or gross is decided by InvoiceService per tax mode.
     *
     * @return Collection<int, array>
     */
    public function items(): Collection
    {
        $raw = $this->rawItems();

        return $raw->values()->map(function ($item, int $index) {
            $arr = $this->toArray($item);
            $object = is_object($item) ? $item : null;

            $quantity = (float) ($arr['quantity'] ?? 1);
            $quantity = $quantity > 0 ? $quantity : 1.0;

            $amount = $arr['amount'] ?? $arr['line_total'] ?? $arr['total'] ?? null;
            if ($amount === null) {
                $unit = $arr['unit_price'] ?? $arr['unit_net'] ?? $arr['price'] ?? 0;
                $amount = Money::round((float) $unit * $quantity);
            }

            return [
                'description' => $this->itemDescription($object, $arr, $index),
                'quantity' => $quantity,
                'amount' => (int) $amount,
                'tax_rate' => isset($arr['tax_rate']) ? (int) $arr['tax_rate'] : null,
                'meta' => array_filter([
                    'purchase_id' => $object?->id ?? $arr['id'] ?? null,
                    'product_id' => $arr['purchasable_id'] ?? $arr['product_id'] ?? null,
                    'sku' => $arr['sku'] ?? null,
                ], fn ($v) => $v !== null),
            ];
        });
    }

    /** @return Collection<int, mixed> */
    protected function rawItems(): Collection
    {
        // laravel-shop Order: purchases via the cart.
        foreach (['directPurchases', 'purchases', 'items', 'lines'] as $relation) {
            if (method_exists($this->order, $relation)) {
                $result = $this->order->{$relation}();

                if ($result instanceof Relation) {
                    $result = $result->get();
                }

                $result = collect($result);
                if ($result->isNotEmpty()) {
                    return $result;
                }
            }
        }

        foreach (['items', 'lines', 'purchases'] as $property) {
            $value = $this->get($property);
            if ($value !== null) {
                return collect($value);
            }
        }

        return collect();
    }

    protected function itemDescription(?object $object, array $arr, int $index): string
    {
        foreach (['description', 'name', 'title'] as $key) {
            if (! empty($arr[$key]) && is_string($arr[$key])) {
                return $arr[$key];
            }
        }

        // laravel-shop ProductPurchase → purchasable (Product) / price.
        if ($object && method_exists($object, 'purchasable')) {
            $product = $object->purchasable;
            $name = $product?->name ?? null;

            if (is_array($name)) {
                $name = $name[app()->getLocale()] ?? reset($name);
            }

            if (is_string($name) && $name !== '') {
                if (method_exists($object, 'price') && ($price = $object->price) && ! empty($price->name)) {
                    return "{$name} – {$price->name}";
                }

                return $name;
            }
        }

        return 'Item '.($index + 1);
    }

    protected function get(string $key): mixed
    {
        $order = $this->order;

        if ($order instanceof Model) {
            $value = $order->getAttribute($key);
            if ($value !== null) {
                return $value;
            }

            return $order->relationLoaded($key) ? $order->getRelation($key) : (method_exists($order, $key) ? $order->{$key} : null);
        }

        if (isset($order->{$key})) {
            return $order->{$key};
        }

        if ($order instanceof \ArrayAccess && isset($order[$key])) {
            return $order[$key];
        }

        return null;
    }

    protected function toArray(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        if ($value instanceof Model) {
            return $value->attributesToArray();
        }

        if ($value instanceof Arrayable) {
            return $value->toArray();
        }

        if (is_object($value)) {
            return json_decode(json_encode($value), true) ?: [];
        }

        return is_array($value) ? $value : [];
    }
}
