<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Incoming stock window
    |--------------------------------------------------------------------------
    |
    | A docket that Receiving has not completed counts as incoming stock (Shop
    | > Find product) while its docket date is within this many days. Dockets
    | that are never completed through Receiving stay `draft` for ever, so the
    | window is what takes them off the list.
    |
    */

    'incoming_window_days' => (int) env('DELIVERIES_INCOMING_WINDOW_DAYS', 10),

];
