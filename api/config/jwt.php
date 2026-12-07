<?php

return [
    /** HS256 signing key for access tokens. */
    'secret' => env('JWT_SECRET'),

    /** Access token lifetime in seconds. */
    'access_ttl' => (int) env('JWT_ACCESS_TTL', 900),

    /** Refresh tokens slide by this many days on each use… */
    'refresh_ttl_days' => (int) env('REFRESH_TTL_DAYS', 30),

    /** …but a session never lasts longer than this many days after sign-in. */
    'refresh_max_days' => (int) env('REFRESH_MAX_DAYS', 90),

    /** Send the refresh cookie only over HTTPS (true in production). */
    'cookie_secure' => (bool) env('COOKIE_SECURE', env('APP_ENV') === 'production'),
];
