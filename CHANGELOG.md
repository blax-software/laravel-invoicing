# Changelog

## 0.4.1 (2026-12-30)

### Fixed

- Two requests issuing the same draft give it one number and fire `InvoiceIssued` once; the second took another
  number and left a gap. A draft cancelled elsewhere can't be issued.
- An unknown locale falls back to `invoicing.default_locale`, as documented, instead of the first supported one.
- A mail that can't be handed over is logged and reported; it no longer breaks the request that issued the invoice.

### Tests

- Every line of `src/` has a test. `composer test:coverage` fails below 100 %, also on GitHub at every push.
