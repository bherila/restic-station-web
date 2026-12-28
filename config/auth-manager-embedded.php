<?php

/*
 * auth-manager inside this app, at /auth. Off unless AUTH_MANAGER_EMBEDDED is on. The package
 * has more settings, with defaults: vendor/bherila/auth-manager/docs/embedded-mode.md.
 */
$keys = env('AUTH_MANAGER_EMBEDDED_KEYS_PATH') ?: storage_path('app/private/auth-manager/oauth');

return [
    // Decided here and not in the service provider, so that the answer survives config:cache.
    'enabled' => filter_var(env('AUTH_MANAGER_EMBEDDED', false), FILTER_VALIDATE_BOOLEAN),

    // Fixed: routes/web.php keeps this path free, and passkeys and sign-ins depend on it.
    'prefix' => 'auth',

    // Someone who signs in at /auth directly goes on to the console.
    'home' => '/oauth/redirect',

    'config' => [
        // The console may ask it to invite people, once "php artisan sign-in:install" has made the keys.
        'application-invitations' => [
            'applications' => array_filter([...array_map(trim(...), explode(',', (string) env('AUTH_MANAGER_APPLICATION_INVITATIONS'))), 'restic-station']),
            'keys_environment' => implode(',', array_filter([env('AUTH_MANAGER_APPLICATION_INVITATION_KEYS'), "restic-station|console|$keys/invitations-public.pem"])),
        ],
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
