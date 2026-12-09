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
    'mail_render' => [
        'url' => env('MAIL_RENDER_URL'),
        'secret' => env('MAIL_RENDER_SECRET'),
        'timeout' => (int) env('MAIL_RENDER_TIMEOUT', 10),
    ],

    'owner' => [
        'name' => env('OWNER_NAME'),
        'email' => env('OWNER_EMAIL'),
        'password' => env('OWNER_PASSWORD'),
    ],

];
