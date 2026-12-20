<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A till product on the coffee stock list: something the coffee bar takes off
 * the shop's shelves (milk, beans). `product_id` is the POS PRODUCTS.ID.
 */
class CoffeeStockProduct extends Model
{
    protected $fillable = ['product_id', 'added_by'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'ID');
    }
}
