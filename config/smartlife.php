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

    // The panel is part of the store's Next.js app, under /admin: https://{site}/admin in production.
    'admin_url' => rtrim((string) env('ADMIN_URL', 'http://localhost:3000/admin'), '/'),

    /*
    | Proxies in front of the app (load balancer, CDN) whose X-Forwarded-* headers are trusted, so
    | request()->ip() is the visitor's address and the per-IP limits stay per visitor. A comma
    | list of IPs or CIDRs, or "*" when the app is reachable only through the proxy. Empty: none.
    */
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    /*
    | Transactional emails (T27): the frontend renders each one. The API posts {event, locale, data}
    | to this URL, signed with an HMAC-SHA256 of the body (X-Signature), and gets {subject, html,
    | text?} back. See x-email-render in docs/openapi.yaml.
    */
    /*
    | Public images (MEDIA_DRIVER): local = the server's public disk (development, tests);
    | cloudinary = Cloudinary under CLOUDINARY_FOLDER, configured by CLOUDINARY_URL
    | (cloudinary://API_KEY:API_SECRET@CLOUD_NAME). Private files always stay on the server.
    */
    'media' => [
        'driver' => env('MEDIA_DRIVER', 'local'),
        'cloudinary' => [
            'url' => env('CLOUDINARY_URL'),
            'folder' => trim((string) env('CLOUDINARY_FOLDER', 'smartlife'), '/'),
        ],
    ],

    /*
    | The storefront's on-demand revalidation (T29, x-revalidate in the contract). Empty URL in
    | development: nothing is sent.
    */
    'revalidate' => [
        'url' => env('STORE_REVALIDATE_URL'),
        'secret' => env('REVALIDATE_SECRET'),
    ],

    /*
    | The storefront server's own requests (REQ20): it sends the key as X-Storefront-Key and gets its
    | own allowance on /search and /search/facets, per endpoint. Empty key: only the per-IP limit.
    */
    'storefront' => [
        'key' => env('STOREFRONT_KEY'),
        'search_per_minute' => 600,
    ],

    /*
    | The developers' monitoring (MON1): GET /health and, with the key in X-Monitor-Key,
    | GET /health/metrics (an empty key refuses everyone). APP_ENV is "production" on staging too, so
    | the environment is named on its own. Without a heartbeat for stale_seconds, the scheduler or the
    | queue worker counts as stopped.
    */
    'monitor' => [
        'environment' => env('MONITOR_ENV'),
        'key' => env('MONITOR_KEY'),
        'release' => env('APP_RELEASE'),
        'stale_seconds' => 300,

        // The developers' alerts (MON2). Either one empty: nothing is sent.
        'telegram' => [
            'token' => env('TELEGRAM_BOT_TOKEN'),
            'chat_id' => env('TELEGRAM_CHAT_ID'),
        ],
    ],

    /*
    | Prices are in USD and also shown in new Syrian pounds (FX1). The USD sell rate in Damascus is
    | read from SP Today three times a day; pound amounts are rounded up to syp_step.
    */
    'exchange_rate' => [
        'url' => env('SPTODAY_API_URL', 'https://api-v2.sp-today.com/api/v1/currencies'),
        'key' => env('SPTODAY_API_KEY'),
        'city' => env('SPTODAY_CITY', 'damascus'),
        'syp_step' => 10,
        'stale_hours' => 24,
        // A reading further than this from the last one waits for the owner to confirm it.
        'max_change_pct' => 10,
    ],

    'mail_render' => [
        'url' => env('MAIL_RENDER_URL'),
        'secret' => env('MAIL_RENDER_SECRET'),
        'timeout' => (int) env('MAIL_RENDER_TIMEOUT', 10),
    ],

    // Panel tokens (owner and staff) expire after this many days; store tokens use SANCTUM_EXPIRATION.
    'admin_token_days' => (int) env('ADMIN_TOKEN_DAYS', 7),

    'owner' => [
        'name' => env('OWNER_NAME'),
        'email' => env('OWNER_EMAIL'),
        'password' => env('OWNER_PASSWORD'),
    ],

];
