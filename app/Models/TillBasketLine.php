<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a TillBasket: a till product and how many (or what weight), or
 * a scanned barcode that matched nothing, which goes to the till as a €0 line
 * for whoever takes the payment to deal with.
 */
class TillBasketLine extends Model
{
    protected $fillable = ['till_basket_id', 'product_code', 'name', 'quantity', 'by_weight', 'unknown_barcode', 'added_by'];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'by_weight' => 'boolean',
        ];
    }

    public function basket(): BelongsTo
    {
        return $this->belongsTo(TillBasket::class, 'till_basket_id');
    }

    public function isUnknown(): bool
    {
        return $this->product_code === null;
    }
}
