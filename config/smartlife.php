<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Owner account
    |--------------------------------------------------------------------------
    |
    | ProductionSeeder creates the single owner account from these values when no
    | owner exists yet. Passwords never live in code.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Front-end URLs
    |--------------------------------------------------------------------------
    |
    | Links in emails point to the store (Next.js) and the admin panel, not to the API.
    |
    */

    'store_url' => rtrim((string) env('STORE_URL', 'http://localhost:3000'), '/'),

    'admin_url' => rtrim((string) env('ADMIN_URL', 'http://localhost:3001'), '/'),

    'owner' => [
        'name' => env('OWNER_NAME'),
        'email' => env('OWNER_EMAIL'),
        'password' => env('OWNER_PASSWORD'),
    ],

];
