<?php

use App\Http\Controllers\ComputersController;
use App\Http\Controllers\ConnectionRequestController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\SignInController;
use Illuminate\Support\Facades\Route;

/*
 * The API behind the React screens, under /api/v1, described in docs/openapi.yaml. It uses the
 * browser session. Computers have a path and keys of their own (routes/computer.php).
 */

// Outside `auth`: a page left open past its session must still be able to sign out. The route
// name is the one auth-laravel lets through while auth-manager is unavailable.
Route::post('/sign-out', [SignInController::class, 'logout'])->name('logout');

Route::middleware('auth')->group(function (): void {
    Route::get('/me', MeController::class)->name('api.me');

    Route::get('/computers', [ComputersController::class, 'index']);
    Route::delete('/computers/{id}', [ComputersController::class, 'destroy'])->whereUuid('id');

    // Few tries, so nobody can find a waiting computer by guessing codes.
    Route::middleware('throttle:20,1,connection-code')->group(function (): void {
        Route::post('/connections/find', [ConnectionRequestController::class, 'find']);
        Route::post('/connections/claim', [ConnectionRequestController::class, 'claim']);
    });
    Route::get('/connections/{id}', [ConnectionRequestController::class, 'show'])->whereUuid('id');
});
