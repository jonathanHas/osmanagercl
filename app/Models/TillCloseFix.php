<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What an admin did about a till close that went wrong (Till close check).
 * Written only by TillCloseFixService. `action` is `fix` (till rows were
 * changed; `changes` lists every one, for undo) or `checked` (looked at and
 * left as it is). An undone row is kept, with `undone_at` set.
 */
class TillCloseFix extends Model
{
    public const ACTION_FIX = 'fix';

    public const ACTION_CHECKED = 'checked';

    protected $fillable = [
        'signature',
        'kind',
        'action',
        'pos_host',
        'title',
        'detail',
        'changes',
        'user_id',
        'undone_at',
        'undone_by',
    ];

    protected $casts = [
        'changes' => 'array',
        'undone_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }

    /** Rows that still stand (not undone). */
    public function scopeStanding(Builder $query): Builder
    {
        return $query->whereNull('undone_at');
    }
}
