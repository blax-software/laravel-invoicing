<?php

namespace Blax\Invoicing\Facades;

use Blax\Invoicing\Models\Invoice;
use Blax\Invoicing\Services\InvoiceService;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Invoice fromOrder(object $order, array $options = [])
 * @method static Invoice issue(Invoice $invoice)
 * @method static Invoice cancel(Invoice $invoice, ?string $reason = null)
 * @method static Invoice storno(Invoice $original, ?string $reason = null, array $options = [])
 * @method static Invoice creditNote(Invoice $original, array $lines, ?string $reason = null, array $options = [])
 * @method static string number(?int $year = null)
 * @method static string render(Invoice $invoice)
 * @method static Invoice|null findForOrder(object $order)
 *
 * @see InvoiceService
 */
class Invoicing extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return InvoiceService::class;
    }
}
