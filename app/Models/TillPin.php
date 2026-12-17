<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One ticket sent to the till's pinned list: for a hamper order or a sample
 * hamper (`customer_request_id`), or for a basket built in the Till section
 * (`till_basket_id`). Where it stands (still pinned, open on a till, sold) is worked out
 * by App\Services\Till\TillPinService; this row only remembers what was sent
 * and, once found, the sale.
 */
class TillPin extends Model
{
    public const STATE_PINNED = 'pinned';

    /** Gone from the pinned list and not sold: a till has it open, or deleted it. */
    public const STATE_OPEN = 'open';

    public const STATE_SOLD = 'sold';

    public const STATE_REMOVED = 'removed';

    public const STATE_LABELS = [
        self::STATE_PINNED => 'On the till',
        self::STATE_OPEN => 'Open at a till',
        self::STATE_SOLD => 'Sold',
        self::STATE_REMOVED => 'Removed',
    ];

    protected $fillable = [
        'uuid',
        'customer_request_id',
        'till_basket_id',
        'name',
        'lines',
        'total',
        'content_hash',
        'pushed_by',
        'pushed_at',
        'removed_at',
        'removed_by',
        'sold_at',
        'receipt_id',
        'ticket_number',
        'payment',
        'sold_total',
    ];

    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'total' => 'decimal:2',
            'sold_total' => 'decimal:2',
            'pushed_at' => 'datetime',
            'removed_at' => 'datetime',
            'sold_at' => 'datetime',
            'ticket_number' => 'integer',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CustomerRequest::class, 'customer_request_id');
    }

    public function basket(): BelongsTo
    {
        return $this->belongsTo(TillBasket::class, 'till_basket_id');
    }

    public function pusher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pushed_by');
    }

    /** Neither sold nor taken back: still somewhere on the till. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('sold_at')->whereNull('removed_at');
    }

    public function isLive(): bool
    {
        return $this->sold_at === null && $this->removed_at === null;
    }

    /** "Paid cash", "Paid card", or the till's tender names when it was something else. */
    public function paymentLabel(): ?string
    {
        return match ($this->payment) {
            null, '' => null,
            'cash' => 'cash',
            'magcard' => 'card',
            default => str_replace(',', ' + ', $this->payment),
        };
    }
}
