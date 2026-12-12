<?php

use App\Support\Origin;

/*
| Cross-origin requests to the API: only the store (Next.js) and the admin panel, plus any extra
| origins in CORS_ALLOWED_ORIGINS (comma separated). The API uses bearer tokens, not cookies.
| Each URL is reduced to its origin: the panel at https://site/admin is the origin https://site.
*/

$origins = array_filter(array_map(Origin::fromUrl(...), [
    (string) env('STORE_URL', 'http://localhost:3000'),
    (string) env('ADMIN_URL', 'http://localhost:3000/admin'),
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
