<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An item listed first on the Christmas order form, ready for a quantity.
 *
 * Linked to a till product by `product_code` (POS PRODUCTS.CODE) or, until a
 * manager links it, just a name: an order line taken from an unlinked favourite
 * is a typed line, grouped by its text and matched to a product later.
 */
class ChristmasOrderFavourite extends Model
{
    protected $fillable = [
        'section',
        'product_code',
        'name',
        'default_unit',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }
}
