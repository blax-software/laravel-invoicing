<?php

namespace Blax\Invoicing\Listeners;

use Blax\Invoicing\Events\InvoiceIssued;
use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Services\InvoiceStorage;
use Blax\Invoicing\Support\Money;
use Blax\Mail\DTOs\OutboundAttachment;
use Blax\Mail\DTOs\OutboundMail;
use Blax\Mail\Models\Mailbox;
use Blax\Mail\Services\MailDispatcher;
use Illuminate\Support\Facades\Log;

/**
 * Registered on InvoiceIssued when laravel-mail is installed and
 * `invoicing.mail.enabled` is true. Builds an OutboundMail (localized
 * subject + body from the `invoicing::mail` lang lines, the PDF as an OutboundAttachment)
 * and hands it to MailDispatcher.
 *
 * Skips when the buyer has no e-mail or no mailbox can send, and reports a
 * dispatch that fails:
 * an invoice must never fail to issue because delivery is misconfigured.
 */
class SendInvoiceMail
{
    public function __construct(protected InvoiceStorage $storage) {}

    public function handle(InvoiceIssued $event): void
    {
        if (! config('invoicing.mail.enabled') || ! class_exists(MailDispatcher::class)) {
            return;
        }

        $invoice = $event->invoice;

        if ($invoice->isCorrection() && ! config('invoicing.mail.corrections', true)) {
            return;
        }

        $to = $invoice->buyer['email'] ?? null;

        if (! $to) {
            Log::info("Invoice {$invoice->number}: buyer has no e-mail, not sending.");

            return;
        }

        $mailbox = $this->mailbox();

        if (! $mailbox) {
            Log::warning("Invoice {$invoice->number}: no mailbox can send, not sending.");

            return;
        }

        // The invoice is issued by now: a mail that can't be handed over is
        // reported, it must not break the request or the other listeners.
        try {
            app(MailDispatcher::class)->dispatch($this->build($invoice, $mailbox, $to));
        } catch (\Throwable $e) {
            Log::error("Invoice {$invoice->number}: the mail could not be dispatched: {$e->getMessage()}");
            report($e);
        }
    }

    /**
     * The DTO, separated so tests and custom listeners can inspect it.
     */
    public function build(Invoice $invoice, object $mailbox, string $to): OutboundMail
    {
        $locale = $invoice->locale ?: config('invoicing.default_locale', 'en');
        $replace = [
            'number' => $invoice->number,
            'seller' => $invoice->seller['name'] ?? config('app.name'),
            'buyer' => $invoice->buyer['name'] ?? '',
            'total' => Money::format($invoice->total_gross, $invoice->currency, $locale),
            'due' => $invoice->due_at?->translatedFormat($locale === 'en' ? 'Y-m-d' : 'd.m.Y') ?? '',
            'corrects' => $invoice->meta['corrects_number'] ?? '',
        ];

        // Credit notes and stornos read `subject_<kind>` / `body_<kind>`.
        $suffix = $invoice->isCorrection() ? '_'.$invoice->kind->value : '';
        $subject = __('invoicing::mail.subject'.$suffix, $replace, $locale);
        $text = __('invoicing::mail.body'.$suffix, $replace, $locale);
        $html = '<p>'.nl2br(e($text)).'</p>';

        // Prefer a filesystem path: SendMailJob serialises the DTO into the
        // queue payload as JSON, which cannot carry raw PDF bytes. Bytes are
        // the fallback for non-local disks (S3 …).
        $attachments = [];
        $path = $this->storage->path($invoice);

        if ($path && is_file($path) && is_readable($path)) {
            $attachments[] = new OutboundAttachment(
                filename: $this->storage->filename($invoice),
                path: $path,
                mimeType: 'application/pdf',
            );
        } elseif ($bytes = $this->storage->contents($invoice)) {
            $attachments[] = new OutboundAttachment(
                filename: $this->storage->filename($invoice),
                bytes: $bytes,
                mimeType: 'application/pdf',
            );
        }

        return new OutboundMail(
            mailbox: $mailbox,
            to: [$to],
            subject: $subject,
            bodyHtml: $html,
            bodyText: $text,
            attachments: $attachments,
            subjectType: $invoice->getMorphClass(),
            subjectId: (string) $invoice->getKey(),
            meta: ['invoice_number' => $invoice->number],
        );
    }

    /** `invoicing.mail.mailbox` id, else the first mailbox that canSend(). */
    protected function mailbox(): ?object
    {
        $model = config('blax-mail.models.mailbox', Mailbox::class);

        if ($id = config('invoicing.mail.mailbox')) {
            $box = $model::query()->find($id);

            return $box && $box->canSend() ? $box : null;
        }

        return $model::query()
            ->where('enabled', true)
            ->orderBy('created_at')
            ->get()
            ->first(fn ($box) => $box->canSend());
    }
}
