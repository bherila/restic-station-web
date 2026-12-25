<?php

namespace App\Providers;

use App\Console\Commands\InstallEmbeddedSignIn;
use App\Http\Middleware\EmbeddedSignInPolicy;
use BWH\AuthManager\Providers\EmbeddedServiceProvider;
use BWH\AuthManager\Support\Mount;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Runs auth-manager inside this app when config/auth-manager-embedded.php says so. Package
 * discovery is off for it and for Passport (composer.json), so nothing of them loads otherwise.
 */
final class EmbeddedSignInServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (config('auth-manager-embedded.enabled')) {
            try {
                $this->app->register(EmbeddedServiceProvider::class);
            } catch (InvalidArgumentException $refused) {
                // It names its own setting, which nobody needs to set here: it comes from APP_URL.
                if (! str_starts_with($refused->getMessage(), 'AUTH_MANAGER_OAUTH_ISSUER') || env('AUTH_MANAGER_OAUTH_ISSUER') !== null) {
                    throw $refused;
                }
                throw new InvalidArgumentException($refused->getMessage().' That comes from APP_URL, which is '.config('app.url').' now. '
                    .'With auth-manager inside this app, it must start with https:// and have no path. http://localhost also works, but only with APP_ENV=local.', previous: $refused);
            }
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
