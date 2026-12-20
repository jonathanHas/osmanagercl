<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stock taken from the shop for the coffee bar. Written only by
 * CoffeeStockService, which lowers the till stock in the same step. An undone
 * movement is kept, with `undone_at` set, and counts for nothing.
 */
class CoffeeStockMovement extends Model
{
    protected $fillable = [
        'product_id',
        'product_code',
        'product_name',
        'quantity',
        'user_id',
        'taken_at',
        'undone_at',
        'undone_by',
    ];

    protected $casts = [
        'quantity' => 'float',
        'taken_at' => 'datetime',
        'undone_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Movements that still stand (not undone). */
    public function scopeStanding(Builder $query): Builder
    {
        return $query->whereNull('undone_at');
    }
}
