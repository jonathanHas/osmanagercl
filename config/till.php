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

];
