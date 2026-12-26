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

## Tax regime: reverse charge and intra-community supply

With `blax-software/laravel-accounting` 0.2 or later installed (it has the Austrian regime built in, registered by its Laravel provider), `fromOrder()` asks the regime of the seller's country (`invoicing.regime.country`, option `regime`) about every `vat` mode sale. It passes the buyer's country and VAT id and the supply kind (`goods` or `service`, config `invoicing.regime.supply_kind`, option `supply_kind`) as a `Booking`.

A regime answers with the legal sentences the invoice needs (`TaxRegime::invoiceNotes()`). Invoicing reads any note as "this sale carries no VAT": every line is written at 0 %, the sentences are frozen in `meta.tax_notes` (code and text, in the invoice's language) and printed under the totals. The buyer's VAT id is already printed in the address block. Credit notes and stornos copy the sentences.

- Gross-quoted prices (`prices_include_tax`): the quoted amount becomes the net, as in small-business mode.
- Austria answers from the buyer's country, VAT id and supply kind: a business in another EU state is `reverse-charge` (services) or `intra-community-supply` (goods), goods leaving the EU are an `export`, a service to a non-EU business with a tax id is `third-country-service`. Domestic sales, private EU buyers and non-EU private service buyers keep the normal VAT. The sentences exist in de and en; an invoice in another language prints the English one. A sale dated before 2025 gets no note.
- No notes, no laravel-accounting, no regime for the country, or a regime that throws an `AccountingException` (a version that is not ready yet): the invoice is written exactly as without this feature, and the exception is logged.
- `small_business` mode never asks the regime.
- Switch off with `invoicing.regime.enabled`.

## Rounding

All amounts are integer cents; rounding is half-up per line. Totals are sums of lines, so the invoice always adds up on paper. Payment providers may round differently on the order total — that difference (rarely more than a cent) is a known trade-off of per-line rounding.
