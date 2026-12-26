# Credit notes and storno

An issued invoice is final: its number, lines and totals never change. To correct one you write a new document that points at it. Both kinds take their number from the same gapless yearly series as invoices, carry the seller, buyer, currency, tax mode and locale of the original as a snapshot, and are issued, stored as PDF and announced with `InvoiceIssued` like any invoice.

| Kind (`InvoiceKind`) | Method | Use it to |
|---|---|---|
| `storno` | `Invoicing::storno($invoice, $reason)` | reverse the whole invoice |
| `credit_note` | `Invoicing::creditNote($invoice, $lines, $reason)` | credit part of it (a returned item, a goodwill amount) |

```php
$storno = Invoicing::storno($invoice, 'wrong address');

// one of two rings came back
$note = Invoicing::creditNote($invoice, [
    ['line' => $invoice->lines[0]->id, 'quantity' => 1],
], 'returned');

// a free-form amount: `gross` or `net` in cents, `tax_rate` in basis points
$note = Invoicing::creditNote($invoice, [
    ['description' => 'Goodwill', 'gross' => 500],
]);
```

Options for both: `issue` (default `true`; `false` leaves a draft without a number), `locale`, `notes`, `meta`.

## What a correction looks like

- `kind` is `storno` or `credit_note`, `corrects_id` is the original. `$invoice->corrects` and `$invoice->corrections` read both directions.
- Quantities and amounts on the lines are negative, unit prices stay positive. The totals are negative.
- No due date: a correction is not payable.
- The PDF is titled "Stornorechnung", "Gutschrift" and so on (en/de/pl), names the corrected invoice and its date, prints the reason, and carries the small-business note when the original had one.
- `meta.corrects_number`, `meta.corrects_issued_at` and `meta.reason` are frozen at creation.

## Rules

- Only an issued, normal invoice can be corrected. A draft, a cancelled invoice, a credit note or a storno cannot.
- A storno needs an invoice without other corrections. After a credit note, credit the rest with `creditNote()`.
- All live corrections together never exceed the original's gross total. `$invoice->creditableGross()` is what is left, `creditedGross()` what is taken. A draft correction reserves its amount until it is issued or cancelled.
- Crediting the last units of a line takes the exact remainder of that line, so partial credits add up to the original to the cent.
- `Invoicing::findForOrder()` and the auto-issue listener only see normal invoices. `Invoice::query()->invoicesOnly()` does the same for your own queries.
- `Invoicing::cancel()` stays what it was (a number-keeping void, meant for drafts and duplicates). Use a storno for an invoice the buyer has received.

## Mail

With `invoicing.mail.enabled`, an issued correction is mailed to the buyer with its own subject and text (`subject_storno`, `body_storno`, `subject_credit_note`, `body_credit_note` in `lang/*/mail.php`). Set `invoicing.mail.corrections` (`INVOICING_MAIL_CORRECTIONS`) to `false` to send invoices only.

## Upgrading

`composer update blax-software/laravel-invoicing && php artisan migrate`. The migration adds `kind` (default `invoice`) and `corrects_id` to the invoices table, guarded by `hasColumn`, so existing rows become normal invoices.
