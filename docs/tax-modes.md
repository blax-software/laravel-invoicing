# Tax modes

## `vat`

Each line carries `tax_rate` in basis points. The PDF shows a VAT column, the subtotal (net), one VAT row per distinct rate, and the gross total. `Invoice::taxBreakdown()` returns `[rate => ['net' => …, 'tax' => …]]`.

`invoicing.vat.prices_include_tax`:

- `true` (default, B2C): order amounts are gross; the net is derived per line.
- `false` (B2B): order amounts are net; VAT is added on top.

## `small_business` — Kleinunternehmerregelung

For Austrian small businesses under § 6 Abs. 1 Z 27 UStG. Every line is written at `tax_rate = 0`, `tax_total` is 0, the PDF hides the VAT column and shows the gross total only, and the legal note is printed in the invoice locale:

| Locale | Note |
|---|---|
| de | Umsatzsteuerbefreit gemäß § 6 Abs. 1 Z 27 UStG (Kleinunternehmerregelung). |
| en | VAT exempt under § 6 (1) 27 of the Austrian VAT Act (small business scheme). |
| pl | Zwolnione z VAT na podstawie § 6 ust. 1 pkt 27 austriackiej ustawy o VAT (UStG) – zasada małego przedsiębiorcy. |

Change the text via `invoicing.small_business.note.<locale>`. The note is frozen into `invoice.meta.small_business_note` at creation so later config edits do not alter issued invoices.

Switch modes globally with `INVOICING_TAX_MODE` or per invoice with the `tax_mode` option.

## Rounding

All amounts are integer cents; rounding is half-up per line. Totals are sums of lines, so the invoice always adds up on paper. Payment providers may round differently on the order total — that difference (rarely more than a cent) is a known trade-off of per-line rounding.
