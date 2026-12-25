<?php

namespace App\Providers;

use App\Console\Commands\InstallEmbeddedSignIn;
use App\Http\Middleware\EmbeddedSignInPolicy;
use BWH\AuthManager\Providers\EmbeddedServiceProvider;
use BWH\AuthManager\Support\Mount;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Runs auth-manager inside this app when config/auth-manager-embedded.php says so. Package
 * discovery is off for it and for Passport (composer.json), so nothing of them loads otherwise.
 */
final class EmbeddedSignInServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (config('auth-manager-embedded.enabled')) {
            $this->app->register(EmbeddedServiceProvider::class);
        }
    }

    public function boot(): void
    {
        $this->commands([InstallEmbeddedSignIn::class]);

        if (config('auth-manager-embedded.enabled')) {
            Route::prependMiddlewareToGroup(Mount::EMBEDDED_WEB, EmbeddedSignInPolicy::class);
            // auth-manager's pages use this directive, which neither it nor Laravel defines.
            Blade::directive('cspNonce', fn (): string => 'nonce="<?php echo e(app(\\Illuminate\\Foundation\\Vite::class)->cspNonce()); ?>"');
        }
    }
}
