<?php

$rawOrigins = trim((string) env('HYU_API_CORS_ORIGINS', '*'));
$allowedOrigins = $rawOrigins === '*' || $rawOrigins === ''
    ? ['*']
    : array_values(array_filter(array_map('trim', explode(',', $rawOrigins))));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Content-Type',
        'Authorization',
        'X-API-Key',
        'Accept',
        'Origin',
        'X-Requested-With',
    ],

    'exposed_headers' => [
        'Content-Disposition',
        'X-RateLimit-Limit',
        'X-RateLimit-Remaining',
    ],

    'max_age' => 0,

    'supports_credentials' => false,
];

