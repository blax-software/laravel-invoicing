<?php

namespace Blax\Invoicing\Support;

use Illuminate\Support\Carbon;

/**
 * Calendar dates on invoices, in the seller's timezone.
 *
 * Timestamps stay in the app timezone (usually UTC). The year of a number,
 * the date printed on the PDF, the due date and the service date are calendar
 * days where the seller lives: an invoice issued at 23:30 UTC on 31 December
 * belongs to the next year in Vienna. `invoicing.timezone` null = app timezone.
 */
class InvoiceDate
{
    public static function timezone(): string
    {
        return config('invoicing.timezone') ?: config('app.timezone', 'UTC');
    }

    /** The same instant, on the seller's clock. For display and the year. */
    public static function local(\DateTimeInterface $moment): Carbon
    {
        return Carbon::instance($moment)->setTimezone(self::timezone());
    }

    /**
     * The seller's calendar day of that instant (default now), as midnight in
     * the app timezone: the form Eloquent `date` columns are read back in.
     */
    public static function day(?\DateTimeInterface $moment = null): Carbon
    {
        return Carbon::parse(self::local($moment ?? now())->toDateString());
    }

    public static function year(?\DateTimeInterface $moment = null): int
    {
        return (int) self::local($moment ?? now())->format('Y');
    }
}
