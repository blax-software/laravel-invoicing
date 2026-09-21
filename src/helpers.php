<?php

use Blax\Invoicing\Services\InvoiceService;

if (! function_exists('invoicing')) {
    /**
     * Resolve the InvoiceService: `invoicing()->fromOrder($order)`.
     */
    function invoicing(): InvoiceService
    {
        return app(InvoiceService::class);
    }
}
