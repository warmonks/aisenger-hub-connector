<?php

return [
    /*
    | The Aisenger Hub's API address, and this app's key and secret from
    | Aisenger → Settings → Integrations. Keep the secret only in .env.
    */
    'url' => env('HUB_URL', 'https://api.aisenger.com'),
    'key' => env('HUB_KEY'),
    'secret' => env('HUB_SECRET'),

    /*
    | What this app offers the Hub. "commerce" enables product, stock, checkout
    | and order tools for the AI.
    */
    'capabilities' => ['commerce'],

    /*
    | Your class implementing Aisenger\HubConnector\Contracts\Commerce, created
    | by `php artisan hub:install`.
    */
    'commerce' => env('HUB_COMMERCE_CLASS', 'App\Hub\HubCommerce'),

    /*
    | Shown on the Hub's Integrations page.
    */
    'app_name' => env('HUB_APP_NAME', env('APP_NAME', 'Laravel')),

    /*
    | Signed requests older or newer than this are refused (seconds).
    */
    'tolerance' => 300,

    /*
    | Events are sent to the Hub on this queue and retried with backoff when the
    | Hub cannot be reached.
    */
    'queue' => env('HUB_QUEUE'),
    'queue_connection' => env('HUB_QUEUE_CONNECTION'),

    'route_prefix' => 'hub/v1',
];
