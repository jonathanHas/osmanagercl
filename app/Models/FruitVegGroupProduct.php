<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product's place in a fruit and veg group. product_id is the till's PRODUCTS.ID
 * and is unique: a product is in at most one group.
 */
class FruitVegGroupProduct extends Model
{
    protected $fillable = ['fruit_veg_group_id', 'product_id'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(FruitVegGroup::class, 'fruit_veg_group_id');
    }
}
