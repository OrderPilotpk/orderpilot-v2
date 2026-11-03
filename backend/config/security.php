<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Superadmin protection
    |--------------------------------------------------------------------------
    | A superadmin sees and changes every business, so signing in needs a second step: a code from an authenticator
    | app. While required, a superadmin without it set up can only reach the setup screen.
    */
    'superadmin' => [
        'two_factor_required' => (bool) env('SUPERADMIN_2FA_REQUIRED', true),
        // Superadmin sessions are short, whatever "remember me" says.
        'token_hours' => (int) env('SUPERADMIN_TOKEN_HOURS', 12),
    ],

    'login' => [
        // Wrong passwords per email address and network address before sign-in pauses.
        'max_attempts' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
        'lockout_seconds' => (int) env('LOGIN_LOCKOUT_SECONDS', 900),
    ],

    'two_factor' => [
        'challenge_minutes' => 5,
        'max_challenge_attempts' => 5,
        'issuer' => env('SUPERADMIN_2FA_ISSUER', 'OrderPilot'),
    ],
];
