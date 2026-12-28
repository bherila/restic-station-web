<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\ComputerKey;
use App\Http\Middleware\SecurityHeaders;
use BWH\Auth\Http\Middleware\RequireActiveProviderSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        // In the `web` group because the API uses the browser session, CSRF protection included.
        web: [__DIR__.'/../routes/web.php'],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // For a service that watches this server. In no group, so that it needs no session.
            Route::get('/health', HealthController::class);
            Route::middleware('web')->prefix('api/v1')->group(base_path('routes/api.php'));
            Route::middleware('throttle:computer')->prefix('api/computer/v1')->group(base_path('routes/computer.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        // The name of a folder can begin or end with a space.
        $middleware->trimStrings(except: ['folders.*', 'sets.*.settings.folders.*']);
        $middleware->alias(['computer' => ComputerKey::class]);
        // Does nothing until BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED is on.
        $middleware->web(append: [RequireActiveProviderSession::class]);
        $middleware->redirectGuestsTo(fn () => route('sign-in'));
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
