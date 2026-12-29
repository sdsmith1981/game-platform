<?php

/*
| Paying for play. Every account gets some free play; after that players buy play-time,
| or the full game, as one-off payments: Stripe on the web, Google Play in the Android
| app. Prices are in the currency's smallest unit (pence). Each game sets its own
| products in its config/billing.php.
*/

return [
    // Register the play-time, checkout and Stripe webhook routes.
    'routes' => true,

    // The app's Inertia page for buying play-time.
    'page' => 'billing/PlayTime',

    'currency' => 'gbp',

    // Free play for every account, in seconds of play-time.
    'free_seconds' => 2 * 3600,

    // id => name, description, price, and either seconds (play-time it adds) or
    // unlocks => true (the full game, for good). google_play_id: its id in Play Console.
    // retired => true takes one off sale: keep it here, so payments already under way,
    // refunds and past purchases still work.
    'products' => [],

    // Purchases outlive a closed account, for the tax records, until they're this old
    // (pruned by `model:prune --model="GamePlatform\Billing\Purchase"`).
    'keep_records_years' => 6,

    // The game checks in this often while it's being played...
    'heartbeat_seconds' => 120,
    // ...and gaps longer than this (a closed tab, a pause) aren't counted.
    'max_heartbeat_gap' => 180,

    // Warn the player when this much play-time is left.
    'warn_seconds' => 10 * 60,
];
