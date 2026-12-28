<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AlertsController;
use App\Http\Controllers\ComputersController;
use App\Http\Controllers\ConnectionRequestController;
use App\Http\Controllers\InvitationsController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\PeopleController;
use App\Http\Controllers\SettingsController;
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
    Route::get('/computers/{id}', [ComputersController::class, 'show'])->whereUuid('id');
    Route::patch('/computers/{id}', [ComputersController::class, 'update'])->whereUuid('id');
    Route::delete('/computers/{id}/history', [ComputersController::class, 'remove'])->whereUuid('id');
    Route::put('/computers/{id}/sets/{set}/change', [SettingsController::class, 'store'])->whereUuid(['id', 'set']);
    Route::delete('/computers/{id}/sets/{set}/change/{change}', [SettingsController::class, 'destroy'])->whereUuid(['id', 'set'])->where('change', '\d{1,18}');
    Route::delete('/computers/{id}', [ComputersController::class, 'destroy'])->whereUuid('id');

    Route::get('/activity', ActivityController::class);

    Route::get('/people', [PeopleController::class, 'index']);
    Route::put('/people/{id}/role', [PeopleController::class, 'update'])->where('id', '[1-9][0-9]{0,17}');
    Route::delete('/people/{id}/care', [PeopleController::class, 'stop'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/invitations', [InvitationsController::class, 'store']);
    Route::delete('/invitations/{id}', [InvitationsController::class, 'destroy'])->where('id', '[1-9][0-9]{0,17}');
    Route::get('/changes', [PeopleController::class, 'changes']);

    Route::get('/alerts', [AlertsController::class, 'show']);
    Route::put('/alerts', [AlertsController::class, 'update']);
    Route::post('/alerts/test', [AlertsController::class, 'test'])->middleware('throttle:5,1,alerts-test');

    // Few tries, so nobody can find a waiting computer by guessing codes.
    Route::middleware('throttle:20,1,connection-code')->group(function (): void {
        Route::post('/connections/find', [ConnectionRequestController::class, 'find']);
        Route::post('/connections/claim', [ConnectionRequestController::class, 'claim']);
    });
    Route::get('/connections/{id}', [ConnectionRequestController::class, 'show'])->whereUuid('id');
});
