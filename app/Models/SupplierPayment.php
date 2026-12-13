<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One payment to one supplier, covering one or more invoices.
 *
 * The amount is not stored: it is the sum of the invoices attached, so it can
 * never drift from them. Written only through SupplierPaymentService.
 */
class SupplierPayment extends Model
{
    public const METHOD_LABELS = [
        'bank_transfer' => 'Bank Transfer',
        'bacs' => 'BACS',
        'cash' => 'Cash',
        'cheque' => 'Cheque',
        'card' => 'Card',
        'credit_card' => 'Credit Card',
        'osaccounts_transfer' => 'OSAccounts',
        'other' => 'Other',
    ];

    protected $fillable = [
        'supplier_id',
        'supplier_name',
        'payment_date',
        'payment_method',
        'payment_reference',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'payment_date' => 'date',
    ];

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(AccountingSupplier::class, 'supplier_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getMethodLabelAttribute(): string
    {
        if (! $this->payment_method) {
            return 'Not recorded';
        }

        return self::METHOD_LABELS[$this->payment_method]
            ?? ucfirst(str_replace('_', ' ', $this->payment_method));
    }

    /**
     * Total paid: the invoices this payment covered. Uses the loaded relation
     * when there is one, so a list page does not query per row.
     */
    public function getTotalAttribute(): float
    {
        return (float) $this->invoices->sum('total_amount');
    }
}
