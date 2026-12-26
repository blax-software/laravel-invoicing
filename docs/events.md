# Events

| Event | Payload | When |
|---|---|---|
| `Blax\Invoicing\Events\InvoiceIssued` | `$invoice` | after the number is assigned, the PDF rendered and stored; also for a credit note or storno (`$invoice->kind`) |
| `Blax\Invoicing\Events\InvoiceCancelled` | `$invoice`, `?string $reason` | after `cancel()` |

```php
Event::listen(InvoiceIssued::class, function (InvoiceIssued $event) {
    $event->invoice->number;
    $event->invoice->pdf_url;
});
```

## Listeners the package ships

| Listener | Event | Condition |
|---|---|---|
| `IssueInvoiceOnOrderPaid` | `Blax\Shop\Events\OrderPaid` | `invoicing.auto_issue` and laravel-shop installed |
| `SendInvoiceMail` | `InvoiceIssued` | `invoicing.mail.enabled` and laravel-mail installed; corrections unless `invoicing.mail.corrections` is `false` |

Both are wired in `InvoicingServiceProvider::boot()` and re-check their config switch when handling, so toggling at runtime works.
