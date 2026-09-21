<?php

namespace Blax\Invoicing\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per year: the last sequence number handed out. Read with
 * `lockForUpdate()` inside a transaction by InvoiceNumberService so two
 * concurrent issues can never draw the same number.
 *
 * @property int $year
 * @property int $last
 */
class InvoiceSequence extends Model
{
    protected $primaryKey = 'year';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = ['year', 'last'];

    protected $casts = [
        'year' => 'integer',
        'last' => 'integer',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('invoicing.tables.invoice_sequences', 'invoice_sequences'));
    }
}
