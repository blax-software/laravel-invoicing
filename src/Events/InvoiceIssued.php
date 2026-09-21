<?php

namespace Blax\Invoicing\Events;

use Blax\Invoicing\Models\Invoice;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Fired once, after the number is assigned and the PDF is stored. */
class InvoiceIssued
{
    use Dispatchable, SerializesModels;

    public function __construct(public Invoice $invoice) {}
}
