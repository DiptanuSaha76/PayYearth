<?php

/*
|--------------------------------------------------------------------------
| Portal hostnames
|--------------------------------------------------------------------------
|
| One application serves several hostnames, each with a single purpose. The
| values are an explicit allowlist: exact hostnames only, no wildcards.
|
| Leave ALL of them empty to run every page on APP_URL (single-host mode, the
| behaviour of releases before multi-subdomain support). Set ALL of them to
| turn host separation on. A partial or invalid set stops the application with
| a clear error instead of silently exposing routes on the wrong host.
|
| Hostnames only: no scheme, port or path. After changing any value rebuild
| BOTH caches: php artisan config:cache && php artisan route:cache
|
*/

$hosts = array_map(
    static fn ($host): string => strtolower(trim((string) $host)),
    [
        'main' => env('PAYYEARTH_MAIN_DOMAIN'),
        'www' => env('PAYYEARTH_WWW_DOMAIN'),
        'api' => env('PAYYEARTH_API_DOMAIN'),
        'merchant' => env('PAYYEARTH_MERCHANT_DOMAIN'),
        'ops' => env('PAYYEARTH_OPS_DOMAIN'),
        'checkout' => env('PAYYEARTH_CHECKOUT_DOMAIN'),
        'docs' => env('PAYYEARTH_DOCS_DOMAIN'),
    ],
);

return [
    'enabled' => array_filter($hosts) !== [],
    'hosts' => $hosts,
];
