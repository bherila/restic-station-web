<?php

namespace App\Auth;

use App\Models\User;
use BWH\Auth\OAuth\Session\ProviderIdentityEnforcement;
use BWH\Auth\OAuth\Session\ProviderIdentityStatusClient;
use BWH\Auth\OAuth\Session\ProviderStatusUnavailable;

/** For work that nobody is signed in for, such as emails. RequireActiveProviderSession looks after sessions. */
final class Access
{
    private bool $answers = true;

    public function __construct(private readonly ProviderIdentityEnforcement $enforcement, private readonly ProviderIdentityStatusClient $status) {}

    /** Only when auth-manager says so. While it can't be reached, a failed backup is still worth an email. */
    public function isWithdrawn(User $person): bool
    {
        if (! $this->answers || $person->oauth_subject === null || $person->oauth_provider !== config('bherila-auth.oauth_client.provider')
            || ! $this->enforcement->enabled()) {
            return false;
        }

        try {
            return $this->status->status($person->oauth_subject) === null;
        } catch (ProviderStatusUnavailable $error) {
            // Asking for each person could take longer than sending the emails may.
            $this->answers = false;
            report($error);

            return false;
        }
    }
}
