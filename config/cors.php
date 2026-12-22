<?php

/*
| The API is server-to-server: requests carry a secret that must never reach a
| browser. No browser origin is therefore allowed by default. List exact
| origins (https://app.example.com) only for a deliberate, reviewed use case.
| Wildcards are rejected at start-up (App\Support\Domains::assertValid).
*/

return [
    'paths' => ['api/*', 'v1/*'],
    'allowed_methods' => ['GET', 'POST'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYYEARTH_CORS_ALLOWED_ORIGINS', ''))))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Content-Type', 'X-Api-Key', 'X-Api-Secret'],
    'exposed_headers' => ['X-Request-Id', 'Retry-After'],
    'max_age' => 0,
    'supports_credentials' => false,
];
