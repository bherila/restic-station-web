<?php

use App\Auth\ConsoleAccounts;

$embedded = filter_var(env('AUTH_MANAGER_EMBEDDED', false), FILTER_VALIDATE_BOOLEAN);
$keys = env('AUTH_MANAGER_EMBEDDED_KEYS_PATH') ?: storage_path('app/private/auth-manager/oauth');

/*
 * Only what differs from the package's own defaults. The package merges by top-level key, so
 * a key named here replaces that whole section.
 */
return [
    // No passwords, passkeys or reset links live here: every sign-in goes through auth-manager.
    'routes' => ['enabled' => false],

    // Inviting people. auth-manager inside this app shares its folder of keys, and "php artisan
    // sign-in:install" makes this pair there.
    'application_invitations' => [
        'issuer' => env('BHERILA_AUTH_INVITATION_ISSUER'),
        'key_id' => env('BHERILA_AUTH_INVITATION_KEY_ID', $embedded ? 'console' : null),
        'private_key_path' => env('BHERILA_AUTH_INVITATION_PRIVATE_KEY_PATH', $embedded ? $keys.'/invitations-private.pem' : null),
        'private_key' => env('BHERILA_AUTH_INVITATION_PRIVATE_KEY'),
        'private_key_passphrase' => env('BHERILA_AUTH_INVITATION_PRIVATE_KEY_PASSPHRASE'),
        'timeout_seconds' => (int) env('BHERILA_AUTH_INVITATION_TIMEOUT_SECONDS', 10),
        'token_cache_store' => env('BHERILA_AUTH_INVITATION_TOKEN_CACHE_STORE'),
    ],

    'oauth_login' => [
        'accounts' => ConsoleAccounts::class,
        'refuse_unverified_email' => true,
        // Alerts go to this address, so auth-manager must have proven it.
        'require_verified_email' => true,
        'redirect_denied_to_provider' => false,
        'reuse_existing_session' => false,
    ],
];
