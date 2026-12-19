<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Delivery extends Model
{
    use HasFactory;

    protected $fillable = [
        'delivery_number',
        'supplier_id',
        'delivery_date',
        'expected_date',
        'status',
        'scan_session_id',
        'received_at',
        'include_in_order_stock',
        'counted_in_order_session_id',
        'counted_in_order_at',
        'total_expected',
        'total_received',
        'import_data',
        'unparsed_lines',
        'notes',
        // Totals verification fields
        'invoice_stated_total',
        'calculated_total',
        'freight_charge',
        'total_discrepancy',
        'manually_added_total',
        'has_discrepancy',
    ];

    protected $casts = [
        'delivery_date' => 'date',
        'expected_date' => 'date',
        'total_expected' => 'decimal:2',
        'total_received' => 'decimal:2',
        'import_data' => 'array',
        'unparsed_lines' => 'array',
        'include_in_order_stock' => 'boolean',
        'counted_in_order_at' => 'datetime',
        'received_at' => 'datetime',
        // Totals verification casts
        'invoice_stated_total' => 'decimal:2',
        'calculated_total' => 'decimal:2',
        'freight_charge' => 'decimal:2',
        'total_discrepancy' => 'decimal:2',
        'manually_added_total' => 'decimal:2',
        'has_discrepancy' => 'boolean',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id', 'SupplierID');
    }

    public function items(): HasMany
    {
        return $this->hasMany(DeliveryItem::class);
    }

    /**
     * The order that counted this delivery as incoming stock.
     */
    public function countedInOrder(): BelongsTo
    {
        return $this->belongsTo(OrderSession::class, 'counted_in_order_session_id');
    }

    public function barrels(): HasMany
    {
        return $this->hasMany(DeliveryBarrel::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DeliveryDocument::class);
    }

    public function getBarrelsTotalAttribute(): float
    {
        return $this->barrels->sum('total');
    }

    public function getCompletionPercentageAttribute(): float
    {
        if ($this->items->isEmpty()) {
            return 0;
        }

        $completeItems = $this->items->where('status', 'complete')->count();

        return ($completeItems / $this->items->count()) * 100;
    }

    public function getStatusBadgeClassAttribute(): string
    {
        return match ($this->status) {
            'draft' => 'bg-gray-100 text-gray-800',
            'receiving' => 'bg-blue-100 text-blue-800',
            'completed' => 'bg-green-100 text-green-800',
            'cancelled' => 'bg-red-100 text-red-800',
            default => 'bg-gray-100 text-gray-800',
        };
    }

    public function scopeActive($query)
    {
        return $query->whereIn('status', ['draft', 'receiving']);
    }

    public function scopeForSupplier($query, int $supplierId)
    {
        return $query->where('supplier_id', $supplierId);
    }

    public function scopeIncludedInOrderStock($query)
    {
        return $query->where('include_in_order_stock', true);
    }
}
