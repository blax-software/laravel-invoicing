# Mail

Needs `blax-software/laravel-mail` and `INVOICING_MAIL_ENABLED=true`. `SendInvoiceMail` listens on `InvoiceIssued`:

1. Recipient: `$invoice->buyer['email']`. None → logged, skipped.
2. Mailbox: `invoicing.mail.mailbox` (a `Mailbox` id) or the first enabled mailbox that `canSend()`. None → warning, skipped.
3. Subject and body from `lang/<locale>/mail.php` with `:number`, `:seller`, `:buyer`, `:total`, `:due`.
4. The PDF as `OutboundAttachment` — by `path` when the disk is local (queue payloads are JSON and cannot carry raw bytes), by `bytes` otherwise.
5. `app(MailDispatcher::class)->dispatch($mail)`.

The listener never throws for delivery reasons, so an invoice is issued even when mail is misconfigured.

Customise the wording with `php artisan vendor:publish --tag=invoicing-lang`. For a different flow, disable `mail.enabled` and register your own listener on `InvoiceIssued`; `SendInvoiceMail::build($invoice, $mailbox, $to)` is public so you can reuse the DTO construction.
