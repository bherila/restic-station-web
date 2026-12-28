<?php

use App\Console\Commands\SendAlerts;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Schedule::command(SendAlerts::class)->everyFiveMinutes();

// Asks auth-manager whose account was deleted, for App\Auth\CloseAccount.
Schedule::command('bherila-auth:consume-identity-tombstones')->everyFiveMinutes()->runInBackground()
    ->when(fn (): bool => filled(config('bherila-auth.oauth_client.client_id')))
    ->onFailure(fn () => Log::warning('Could not end access for all accounts that auth-manager deleted, or not ask for them. The next try is in five minutes.'));
