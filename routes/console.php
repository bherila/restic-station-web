<?php

use App\Console\Commands\SendAlerts;
use App\Models\Invitation;
use App\Models\SettingsChange;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Schedule::command(SendAlerts::class)->everyFiveMinutes();

Schedule::command('model:prune', ['--model' => [Invitation::class, SettingsChange::class]])->daily();

// Asks auth-manager whose account was deleted, for App\Auth\CloseAccount.
Schedule::command('bherila-auth:consume-identity-tombstones')->everyFiveMinutes()->runInBackground()
    ->when(fn (): bool => filled(config('bherila-auth.oauth_client.client_id')))
    ->onFailure(fn () => Log::warning('Something went wrong with accounts that auth-manager deleted: asking for them, closing them, or saying that it is done. The next try is in five minutes.'));

// Asks auth-manager whose two accounts became one, and moves the account here to the one that was kept.
Schedule::command('bherila-auth:consume-identity-merges')->everyFiveMinutes()->withoutOverlapping(30)->runInBackground()
    ->when(fn (): bool => filled(config('bherila-auth.oauth_client.client_id')));
