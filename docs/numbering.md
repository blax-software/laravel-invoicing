# Numbering

`InvoiceNumberService` keeps one row per year in `invoice_sequences` (`year`, `last`).

```php
Invoicing::number();      // "2026-00001" — draws and reserves the next number
Invoicing::number(2027);  // "2027-00001"

app(InvoiceNumberService::class)->nextSequence(2026); // [2026, 2]
app(InvoiceNumberService::class)->format(2026, 42);   // "2026-00042"
app(InvoiceNumberService::class)->current(2026);      // 2
```

## Guarantees

- **Gapless**: the counter is incremented inside `DB::transaction()` after `lockForUpdate()`. Concurrent issuers queue on the row lock and get consecutive numbers. A rolled-back transaction does not burn a number.
- **Never reused**: `cancel()` leaves the number on the cancelled invoice; the cancelled row documents the gap for the tax office.
- **Assigned once**: `issue()` assigns a number only when the invoice has none; calling it again is a no-op.
- **Per-year**: the year is the one of `issued_at` in the seller's timezone (`invoicing.timezone`); a new year starts at 1.

## Timezone

Most apps run in UTC. An invoice issued at 00:30 on 1 January in Vienna is still 31 December in UTC, so it would get a number and a date of the old year. Set `INVOICING_TIMEZONE=Europe/Vienna`: the year in the number, the printed invoice date, the due date, the service date and the date a correction quotes are then Austrian calendar days. `issued_at` stays a timestamp in the app timezone. Without the setting everything uses the app timezone, as before 0.4.

## Format

`invoicing.number.format`, default `{prefix}{year}-{seq:5}`:

| Placeholder | |
|---|---|
| `{prefix}` | `invoicing.number.prefix` |
| `{year}` | four-digit year |
| `{seq}` | the sequence, unpadded |
| `{seq:N}` | zero-padded to N digits (grows beyond N when needed) |
