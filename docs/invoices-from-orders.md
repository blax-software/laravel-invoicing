# Invoices from orders

```php
$invoice = Invoicing::fromOrder($order, [
    'locale' => 'de',          // en | de | pl; 'at' → 'de'; unknown → default_locale
    'issue' => true,           // false → draft, call Invoicing::issue() later
    'service_date' => '2026-09-01',
    'notes' => 'Danke für deinen Einkauf!',
    'tax_mode' => 'vat',       // override config for this invoice
    'tax_rate' => 1000,        // basis points for VAT lines that carry none
    'buyer' => ['uid' => 'ATU99999999'],  // merged over the snapshot
]);
```

## The order contract (`Blax\Invoicing\Support\OrderReader`)

| Need | laravel-shop `Order` | Plain object / array |
|---|---|---|
| Items | `directPurchases()` → `purchases()` (`ProductPurchase`: `purchasable->name`, `quantity`, `amount`) | `items` — each `name`/`description`, `quantity`, `amount` (line total, cents) or `unit_price`, optional `tax_rate` |
| Buyer | `billing_address` (`name, email, phone, line1, line2, postal_code, city, state, country, uid`), fallback `customer` (`name`, `email`) | same keys |
| Currency | `currency` | `currency` (default `EUR`) |
| Extra lines | `amount_shipping`, `amount_discount` | same |
| VAT rate hint | `amount_tax` + `amount_subtotal` | same |
| Locale | `locale`, `meta.locale`, `customer.locale` | same |
| Reference | `order_number` | `order_number`, `number`, `reference`, `id` |

`billing_address` may be an array, an object (Eloquent `object` cast) or a JSON string.

When the order is an Eloquent model it is linked through the `invoiceable` morph; otherwise `meta.order_id` carries its id so `findForOrder()` still works.

## Line math

Per line, `amount` is what the customer was charged for the whole line.

| Mode | `line_net` | `line_tax` | `line_gross` |
|---|---|---|---|
| `small_business` | `amount` | `0` | `amount` |
| `vat`, gross prices | `round(amount·10000 / (10000+rate))` | `gross − net` | `amount` |
| `vat`, net prices | `amount` | `round(net·rate/10000)` | `net + tax` |

`unit_net = round(line_net / quantity)`. Invoice totals are sums of the lines. Discounts are a line with a negative amount.

The fallback VAT rate is: `tax_rate` option → derived from the order's `amount_tax / (amount_subtotal − amount_tax)` snapped to 0.1 % → `invoicing.vat.default_rate`.
