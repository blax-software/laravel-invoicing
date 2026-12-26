<?php

namespace Blax\Invoicing\Models;

use Blax\Invoicing\Enums\InvoiceKind;
use Blax\Invoicing\Enums\InvoiceStatus;
use Blax\Invoicing\Enums\TaxMode;
use Blax\Invoicing\Services\InvoiceStorage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string|null $number assigned on issue(), never reused
 * @property int|null $year
 * @property int|null $sequence
 * @property InvoiceKind $kind invoice, credit_note or storno
 * @property string|null $corrects_id the invoice a credit note or storno corrects
 * @property InvoiceStatus $status
 * @property Carbon|null $issued_at
 * @property Carbon|null $due_at
 * @property Carbon|null $service_date
 * @property string $currency
 * @property string $locale
 * @property TaxMode $tax_mode
 * @property array $seller snapshot of config('invoicing.seller') at creation
 * @property array $buyer name, email, phone, line1, line2, postal_code, city, state, country, uid
 * @property string|null $invoiceable_type
 * @property string|null $invoiceable_id
 * @property int $subtotal_net cents
 * @property int $tax_total cents
 * @property int $total_gross cents
 * @property string|null $notes
 * @property array|null $meta
 * @property-read string|null $pdf_url
 * @property-read string|null $pdf_path
 * @property-read Collection<int, InvoiceLine> $lines
 */
class Invoice extends Model
{
    use HasUuids;

    protected $fillable = [
        'number',
        'year',
        'sequence',
        'kind',
        'corrects_id',
        'status',
        'issued_at',
        'due_at',
        'service_date',
        'currency',
        'locale',
        'tax_mode',
        'seller',
        'buyer',
        'invoiceable_type',
        'invoiceable_id',
        'subtotal_net',
        'tax_total',
        'total_gross',
        'notes',
        'meta',
    ];

    protected $casts = [
        'year' => 'integer',
        'sequence' => 'integer',
        'kind' => InvoiceKind::class,
        'status' => InvoiceStatus::class,
        'issued_at' => 'datetime',
        'due_at' => 'date',
        'service_date' => 'date',
        'tax_mode' => TaxMode::class,
        'seller' => 'array',
        'buyer' => 'array',
        'subtotal_net' => 'integer',
        'tax_total' => 'integer',
        'total_gross' => 'integer',
        'meta' => 'array',
    ];

    protected $attributes = [
        'kind' => 'invoice',
        'status' => 'draft',
        'currency' => 'EUR',
        'tax_mode' => 'vat',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('invoicing.tables.invoices', 'invoices'));
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function lines(): HasMany
    {
        return $this->hasMany(config('invoicing.models.invoice_line', InvoiceLine::class), 'invoice_id')
            ->orderBy('sort');
    }

    /** The source document, e.g. a laravel-shop Order. */
    public function invoiceable(): MorphTo
    {
        return $this->morphTo();
    }

    /** The invoice this credit note or storno corrects (null on a normal invoice). */
    public function corrects(): BelongsTo
    {
        return $this->belongsTo(config('invoicing.models.invoice', self::class), 'corrects_id');
    }

    /** Credit notes and stornos written against this invoice. */
    public function corrections(): HasMany
    {
        return $this->hasMany(config('invoicing.models.invoice', self::class), 'corrects_id')
            ->orderBy('created_at');
    }

    /*
    |--------------------------------------------------------------------------
    | State
    |--------------------------------------------------------------------------
    */

    public function isDraft(): bool
    {
        return $this->status === InvoiceStatus::Draft;
    }

    public function isIssued(): bool
    {
        return $this->status === InvoiceStatus::Issued;
    }

    public function isCancelled(): bool
    {
        return $this->status === InvoiceStatus::Cancelled;
    }

    public function isCorrection(): bool
    {
        return $this->kind->isCorrection();
    }

    public function isCreditNote(): bool
    {
        return $this->kind === InvoiceKind::CreditNote;
    }

    public function isStorno(): bool
    {
        return $this->kind === InvoiceKind::Storno;
    }

    /** True once a live (not cancelled) storno exists for this invoice. */
    public function isStornoed(): bool
    {
        return $this->corrections()
            ->where('kind', InvoiceKind::Storno->value)
            ->where('status', '!=', InvoiceStatus::Cancelled->value)
            ->exists();
    }

    /** Gross cents already credited by live credit notes and stornos (positive). */
    public function creditedGross(): int
    {
        return -(int) $this->corrections()
            ->where('status', '!=', InvoiceStatus::Cancelled->value)
            ->sum('total_gross');
    }

    /** Gross cents that credit notes may still take off this invoice. */
    public function creditableGross(): int
    {
        return max(0, $this->total_gross - $this->creditedGross());
    }

    public function isSmallBusiness(): bool
    {
        return $this->tax_mode === TaxMode::SmallBusiness;
    }

    /** Recompute the three totals from the lines (does not save). */
    public function recalculateTotals(): static
    {
        $lines = $this->relationLoaded('lines') ? $this->lines : $this->lines()->get();

        $this->subtotal_net = (int) $lines->sum('line_net');
        $this->tax_total = (int) $lines->sum('line_tax');
        $this->total_gross = (int) $lines->sum('line_gross');

        return $this;
    }

    /** VAT grouped by rate: [rate_bp => ['net' => cents, 'tax' => cents]]. */
    public function taxBreakdown(): array
    {
        $out = [];

        foreach ($this->lines as $line) {
            $out[$line->tax_rate] ??= ['net' => 0, 'tax' => 0];
            $out[$line->tax_rate]['net'] += $line->line_net;
            $out[$line->tax_rate]['tax'] += $line->line_tax;
        }

        ksort($out);

        return $out;
    }

    /*
    |--------------------------------------------------------------------------
    | PDF
    |--------------------------------------------------------------------------
    */

    public function getPdfUrlAttribute(): ?string
    {
        return app(InvoiceStorage::class)->url($this);
    }

    public function getPdfPathAttribute(): ?string
    {
        return app(InvoiceStorage::class)->path($this);
    }

    public function hasPdf(): bool
    {
        return app(InvoiceStorage::class)->exists($this);
    }

    /*
    |--------------------------------------------------------------------------
    | Scopes
    |--------------------------------------------------------------------------
    */

    /** Only normal invoices, no credit notes or stornos. */
    public function scopeInvoicesOnly($query)
    {
        return $query->where('kind', InvoiceKind::Invoice->value);
    }

    public function scopeIssued($query)
    {
        return $query->where('status', InvoiceStatus::Issued->value);
    }

    public function scopeForInvoiceable($query, Model $model)
    {
        return $query
            ->where('invoiceable_type', $model->getMorphClass())
            ->where('invoiceable_id', $model->getKey());
    }
}
