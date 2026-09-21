<?php

namespace Blax\Invoicing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $invoice_id
 * @property int $sort
 * @property string $description
 * @property float $quantity
 * @property int $unit_net cents
 * @property int $tax_rate basis points (2000 = 20 %)
 * @property int $line_net cents
 * @property int $line_tax cents
 * @property int $line_gross cents
 * @property array|null $meta
 */
class InvoiceLine extends Model
{
    use HasUuids;

    protected $fillable = [
        'invoice_id',
        'sort',
        'description',
        'quantity',
        'unit_net',
        'tax_rate',
        'line_net',
        'line_tax',
        'line_gross',
        'meta',
    ];

    protected $casts = [
        'sort' => 'integer',
        'quantity' => 'float',
        'unit_net' => 'integer',
        'tax_rate' => 'integer',
        'line_net' => 'integer',
        'line_tax' => 'integer',
        'line_gross' => 'integer',
        'meta' => 'array',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('invoicing.tables.invoice_lines', 'invoice_lines'));
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(config('invoicing.models.invoice', Invoice::class), 'invoice_id');
    }

    /** Tax rate as a percentage float, e.g. 20.0. */
    public function getTaxPercentAttribute(): float
    {
        return $this->tax_rate / 100;
    }
}
