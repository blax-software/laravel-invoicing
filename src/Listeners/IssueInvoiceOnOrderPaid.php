<?php

namespace Blax\Invoicing\Listeners;

use Blax\Invoicing\Services\InvoiceService;

/**
 * Registered on `Blax\Shop\Events\OrderPaid` when laravel-shop is installed
 * and `invoicing.auto_issue` is true. Idempotent: an order gets one live
 * invoice; only a cancelled invoice makes room for a new one.
 *
 * Typed against `object` so the class loads without laravel-shop.
 */
class IssueInvoiceOnOrderPaid
{
    public function __construct(protected InvoiceService $invoices) {}

    public function handle(object $event): void
    {
        if (! config('invoicing.auto_issue')) {
            return;
        }

        $order = $event->order ?? null;

        if (! is_object($order)) {
            return;
        }

        if ($this->invoices->findForOrder($order)) {
            return;
        }

        $this->invoices->fromOrder($order);
    }
}
