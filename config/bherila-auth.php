<?php

use App\Auth\ConsoleAccounts;

/*
 * Only what differs from the package's own defaults. The package merges by top-level key, so
 * a key named here replaces that whole section.
 */
return [
    // No passwords, passkeys or reset links live here: every sign-in goes through auth-manager.
    'routes' => ['enabled' => false],

    'oauth_login' => [
        'accounts' => ConsoleAccounts::class,
        'refuse_unverified_email' => true,
        // Alerts go to this address, so auth-manager must have proven it.
        'require_verified_email' => true,
        'redirect_denied_to_provider' => false,
        'reuse_existing_session' => false,
    ],
];
