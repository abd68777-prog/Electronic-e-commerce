<?php

/*
| Cross-origin requests to the API: only the store (Next.js) and the admin panel, plus any extra
| origins in CORS_ALLOWED_ORIGINS (comma separated). The API uses bearer tokens, not cookies.
*/

$origins = array_filter(array_map('trim', [
    rtrim((string) env('STORE_URL', 'http://localhost:3000'), '/'),
    rtrim((string) env('ADMIN_URL', 'http://localhost:3001'), '/'),
    ...explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')),
]));

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_unique($origins)),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Retry-After'],

    'max_age' => 3600,

    'supports_credentials' => false,

];
