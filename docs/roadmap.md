# Roadmap

Decided 2026-12-26 (Fabian): laravel-invoicing is extended, not replaced, and it composes small packages instead of growing their duties inside itself. Every sub-package stays a soft dependency, detected at runtime like laravel-shop, laravel-files and laravel-mail today. Installed alone, the package keeps working as it does now.

| Sub-package | What invoicing takes from it | Without it |
|---|---|---|
| [laravel-files](https://forgejo.blax.at/blax-software/laravel-files) | PDFs as files (exists) | PDF on a Laravel disk (exists) |
| [laravel-accounting](https://forgejo.blax.at/blax-software/laravel-accounting) (the Austrian regime is built in since 0.2; the former package `laravel-accounting-austria` is superseded) | the legal VAT note (reverse charge, intra-community supply, small business), thresholds (recipient UID above 10,000 EUR gross, Kleinbetragsrechnung up to 400 EUR), default-interest rate | the config keys and notes the package has today |
| [laravel-ledger](https://forgejo.blax.at/blax-software/laravel-ledger) | payments: an invoice is allocated to bank entries, paid and open amounts come from them | `mark paid` by hand |
| [laravel-mail](https://forgejo.blax.at/blax-software/laravel-mail) | sending invoices, reminders and Mahnungen (exists) | no mail |

The contracts live in the sub-packages, so invoicing never needs to know a country or a bank.

## Versions

| Version | What | Done when |
|---|---|---|
| 0.1.0 | first tag of today's state, so consumers can require `^0.1` instead of `dev-master` | tag exists |
| 0.2 (done 2026-12-26) | credit notes and storno: a correction references the original, has its own number, negated lines; cancelling keeps the number as today ([corrections.md](corrections.md)) | numbers stay gapless under a storno |
| 0.3 (done 2026-12-26) | VAT notes from the regime of `laravel-accounting` when installed ([tax-modes.md](tax-modes.md)); proven against the real Austrian regime of `laravel-accounting` 0.2 (`tests/Unit/AustrianRegimeNotesTest.php`) | a reverse-charge sale prints the legal sentence in de and en (done) |
| 0.3b | thresholds from the regime (recipient UID above 10,000 EUR gross, Kleinbetragsrechnung up to 400 EUR, default interest) | needs an `invoiceRules()` method on the `TaxRegime` contract of laravel-accounting (planned for its 0.3) |
| 0.4 | payments and open items: `invoice_payments` allocation to ledger entries (FIFO by invoice date), `due_at`, partial payments, `InvoicePaid` event, unpaid scope | an invoice turns paid from a bank entry |
| 0.5 | dunning: reminder and up to two Mahnungen, fees, Austrian default interest, mail | levels advance by due date only |
| 0.6 | offers that convert to invoices | converting keeps the lines |
| 0.7 | recurring invoices: template, schedule, daily command; Nukleux's own `recurring_invoices` tables move to it | Nukleux issues the same invoices as before |
| 0.8 | recipient VAT id check behind a contract (VIES driver) | a bad UID is refused when saved |

Nukleux's own invoice tables are replaced by this package in these steps, one at a time, with its tests as the guard. Consumers pinned to `dev-master` (nirioci-shop and others) are not affected: everything is additive.
