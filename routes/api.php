<?php

use App\Http\Controllers\MeController;
use App\Http\Controllers\SignInController;
use Illuminate\Support\Facades\Route;

/*
 * The API behind the React screens, under /api/v1, described in docs/openapi.yaml. It uses the
 * browser session. Computers will get a path and keys of their own.
 */

// Outside `auth`: a page left open past its session must still be able to sign out. The route
// name is the one auth-laravel lets through while auth-manager is unavailable.
Route::post('/sign-out', [SignInController::class, 'logout'])->name('logout');

Route::middleware('auth')->group(function (): void {
    Route::get('/me', MeController::class)->name('api.me');
});
