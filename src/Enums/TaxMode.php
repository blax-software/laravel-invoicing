<?php

namespace Blax\Invoicing\Enums;

enum TaxMode: string
{
    /** Lines carry a VAT rate; totals show net, VAT per rate and gross. */
    case Vat = 'vat';

    /** Austrian Kleinunternehmerregelung: 0 % on every line plus the legal note. */
    case SmallBusiness = 'small_business';

    public static function fromConfig(?string $value = null): self
    {
        return self::tryFrom($value ?? (string) config('invoicing.tax_mode', 'vat')) ?? self::Vat;
    }
}
