<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pinned tickets
    |--------------------------------------------------------------------------
    |
    | When on, hamper orders and sample hampers can be sent to the till's pinned
    | tickets (the POS table SHAREDTICKETS). Off by default: the ticket is a
    | Java object written for uniCenta oPOS 3.91.3, so it is switched on per
    | install once a test ticket has been opened on a real till.
    | See docs/features/till-pinned-tickets.md.
    |
    */

    'pins_enabled' => (bool) env('TILL_PINS_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Sold by weight
    |--------------------------------------------------------------------------
    |
    | The till has no scale and PRODUCTS.ISSCALE is off on every product, so
    | nothing in uniCenta says which products are weighed. Fruit and veg carry
    | it in vegDetails (unit kg); for everything else it is the category. A
    | product in one of these POS categories is asked for as a weight when it
    | is added to a basket.
    |
    */

    'weighed_categories' => array_values(array_filter(array_map('trim', explode(',', (string) env('TILL_WEIGHED_CATEGORIES', '032'))))),

];
