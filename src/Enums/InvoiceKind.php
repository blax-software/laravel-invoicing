<?php

namespace Blax\Invoicing\Enums;

enum InvoiceKind: string
{
    /** The normal outgoing invoice. */
    case Invoice = 'invoice';

    /** Credits part of an issued invoice (Gutschrift / Teilstorno). */
    case CreditNote = 'credit_note';

    /** Reverses a whole issued invoice (Stornorechnung). */
    case Storno = 'storno';

    /** Credit notes and stornos point at the invoice they correct. */
    public function isCorrection(): bool
    {
        return $this !== self::Invoice;
    }
}
