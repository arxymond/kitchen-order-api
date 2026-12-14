<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Kitchen capacity (N)
    |--------------------------------------------------------------------------
    |
    | Maximum number of active (being prepared) orders. Non-VIP orders are
    | rejected with 429 once this limit is reached. VIP orders bypass it.
    |
    */

    'capacity' => (int) env('KITCHEN_CAPACITY', 5),

    /*
    |--------------------------------------------------------------------------
    | Preparation time
    |--------------------------------------------------------------------------
    |
    | How long (seconds) the kitchen needs to prepare one order. Used to
    | estimate the next available pickup time when the kitchen is full, and
    | as the delay for background auto-completion.
    |
    */

    'prep_seconds' => (int) env('KITCHEN_PREP_SECONDS', 60),

    /*
    |--------------------------------------------------------------------------
    | Background auto-completion
    |--------------------------------------------------------------------------
    |
    | When enabled, every accepted order schedules a queued job that marks it
    | completed after `prep_seconds`, simulating the kitchen finishing it.
    | Requires a queue worker: `php artisan queue:work`.
    |
    */

    'auto_complete' => (bool) env('KITCHEN_AUTO_COMPLETE', true),

];
