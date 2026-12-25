<?php

/*
 * auth-manager inside this app, at /auth. Off unless AUTH_MANAGER_EMBEDDED is on. The package
 * has more settings, with defaults: vendor/bherila/auth-manager/docs/embedded-mode.md.
 */
return [
    // Decided here and not in the service provider, so that the answer survives config:cache.
    'enabled' => filter_var(env('AUTH_MANAGER_EMBEDDED', false), FILTER_VALIDATE_BOOLEAN),

    // Fixed: routes/web.php keeps this path free, and passkeys and sign-ins depend on it.
    'prefix' => 'auth',

    // Someone who signs in at /auth directly goes on to the console.
    'home' => '/oauth/redirect',

    'config' => [
        'auth-manager' => [
            // Random subjects. With the default, which counts from 1, someone here could have the
            // same subject as someone else at another auth-manager and reach their computers.
            'subjects' => ['opaque' => true],
            // The first manager starts without a password they know, and may set one after
            // signing in with an emailed code.
            'sign_in' => ['verified_password_change' => filter_var(env('AUTH_MANAGER_ALLOW_VERIFIED_PASSWORD_CHANGE', true), FILTER_VALIDATE_BOOLEAN)],
        ],
    ],
];
