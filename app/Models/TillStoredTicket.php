<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A ticket taken off the till's pinned list and kept here: the till's own
 * SHAREDTICKETS row, byte for byte, with who took it off and when, and who put
 * it back. Rows are never deleted; a restored one is the record that it happened.
 *
 * Written only by App\Services\Till\TillPinService.
 */
class TillStoredTicket extends Model
{
    protected $fillable = [
        'ticket_id', 'name', 'app_user', 'pickup_id', 'content', 'content_hash',
        'total', 'line_count', 'pinned_at', 'stored_by', 'stored_at', 'restored_by', 'restored_at',
    ];

    protected $casts = [
        'pickup_id' => 'integer',
        'total' => 'decimal:2',
        'line_count' => 'integer',
        'pinned_at' => 'datetime',
        'stored_at' => 'datetime',
        'restored_at' => 'datetime',
    ];

    public function storer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stored_by');
    }

    public function restorer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restored_by');
    }

    /** Still kept here, not put back. */
    public function scopeKept(Builder $query): Builder
    {
        return $query->whereNull('restored_at');
    }

    /** The ticket's bytes as the till wrote them. */
    public function bytes(): ?string
    {
        return $this->content === null ? null : base64_decode($this->content, true);
    }
}
