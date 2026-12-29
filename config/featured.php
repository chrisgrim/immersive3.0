<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Featured events on What's New
    |--------------------------------------------------------------------------
    |
    | An admin can feature an event (the arrow on its card, the control on its
    | page, "Approve and Feature" in the queue). Featuring sets its
    | featured_rank to max_rank; the search listing shows featured events
    | first, highest rank on top, then everything in approval order.
    |
    | Every decay_days the rank drops one point (ei:decay-featured, hourly),
    | so with 5 and 3 an event stays featured for about two weeks. Setting
    | the rank by hand restarts that clock.
    |
    | Both come from the server .env (FEATURED_MAX_RANK, FEATURED_DECAY_DAYS)
    | so the timing can be tuned without a code change. max_rank is also the
    | upper bound the API accepts, and the event page offers 0..max_rank.
    |
    */

    'max_rank' => (int) env('FEATURED_MAX_RANK', 5),

    'decay_days' => (int) env('FEATURED_DECAY_DAYS', 3),

];
