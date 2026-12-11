<?php

return [
    /*
    |--------------------------------------------------------------------------
    | External Integration API Keys (for /api/v1/auth/token exchange)
    |--------------------------------------------------------------------------
    |
    | Comma-separated list of API keys that external applications exchange
    | at POST /api/v1/auth/token to obtain a short-lived Bearer JWT.
    |
    */
    'keys' => array_values(array_filter(array_map(
        static fn (string $key): string => trim($key),
        explode(',', (string) env('HYU_API_KEYS', ''))
    ))),

    /*
    |--------------------------------------------------------------------------
    | JWT (HS256) Configuration
    |--------------------------------------------------------------------------
    */
    'jwt_secret'      => env('HYU_JWT_SECRET'),
    'jwt_ttl_minutes' => max(1, (int) env('HYU_JWT_TTL', 60)),

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting & Pagination
    |--------------------------------------------------------------------------
    */
    'rate_limit_per_minute' => max(1, (int) env('HYU_API_RATE_LIMIT', 120)),
    'default_per_page'      => 20,
    'max_per_page'          => 100,
];

