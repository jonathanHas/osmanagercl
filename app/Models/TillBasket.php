<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A basket built in OS Manager's Till section: a customer's shopping scanned
 * on a phone, or rung up on the till-style screen. Sent to the till's pinned
 * tickets by App\Services\Till\TillPinService; each send is a TillPin.
 *
 * Written through App\Services\Till\TillBasketService.
 */
class TillBasket extends Model
{
    protected $fillable = ['day', 'day_number', 'label', 'created_by', 'abandoned_at'];

    protected function casts(): array
    {
        return [
            'day' => 'date',
            'day_number' => 'integer',
            'abandoned_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(TillBasketLine::class)->orderBy('id');
    }

    /** Tickets sent to the till for this basket, newest first. */
    public function tillPins(): HasMany
    {
        return $this->hasMany(TillPin::class)->orderByDesc('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Still being built or still on its way to a sale: not given up on. */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('abandoned_at');
    }

    /** "Scan 14", the short name staff and the customer say out loud. */
    public function number(): string
    {
        return 'Scan '.$this->day_number;
    }
}
