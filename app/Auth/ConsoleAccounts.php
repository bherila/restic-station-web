<?php

namespace App\Auth;

use BWH\Auth\OAuth\Login\RelyingPartyAccounts;
use BWH\Auth\OAuth\OAuthIdentity;
use Illuminate\Support\Arr;

/** The shared account rules, for a users table that has no password column. */
final class ConsoleAccounts extends RelyingPartyAccounts
{
    public function newAccountAttributes(OAuthIdentity $identity): array
    {
        return Arr::except(parent::newAccountAttributes($identity), 'password');
    }
}
