<?php

namespace App\Providers;

use App\Auth\CloseAccount;
use BWH\Auth\OAuth\Lifecycle\IdentityTombstoneHandler;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(IdentityTombstoneHandler::class, CloseAccount::class);
    }

    public function boot(): void
    {
        // Someone waits for the test email. SendAlerts has more time.
        config(['mail.mailers.smtp.timeout' => 20]);

        // Per key, so one computer can't use up the turn of another behind the same address. The
        // second limit is for someone who sends a new key each time.
        RateLimiter::for('computer', fn (Request $request): array => [
            Limit::perMinute(60)->by('computer-key:'.hash('sha256', (string) $request->bearerToken())),
            Limit::perMinute(600)->by('computer-address:'.$request->ip()),
        ]);
    }
}
