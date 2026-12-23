<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A hand-made group of fruit and veg products, totalled on the F&V order review.
 * Written only by App\Services\FruitVegGroupService.
 */
class FruitVegGroup extends Model
{
    protected $fillable = ['name'];

    public function products(): HasMany
    {
        return $this->hasMany(FruitVegGroupProduct::class);
    }
}
