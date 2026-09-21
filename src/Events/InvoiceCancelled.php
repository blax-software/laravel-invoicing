<?php

namespace Blax\Invoicing\Events;

use Blax\Invoicing\Models\Invoice;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Fired after an invoice is set to cancelled. The number stays reserved. */
class InvoiceCancelled
{
    use Dispatchable, SerializesModels;

    public function __construct(public Invoice $invoice, public ?string $reason = null) {}
}
