<?php

use App\Http\Controllers\Computer\CheckInController;
use App\Http\Controllers\Computer\ConnectionController;
use App\Http\Controllers\Computer\SettingsChangesController;
use Illuminate\Support\Facades\Route;

/*
 * The API for computers, under /api/computer/v1, described in docs/computer-api.yaml. No cookies
 * and no session: a computer sends its own key with every request.
 */
Route::middleware('computer')->group(function (): void {
    Route::post('/connection', [ConnectionController::class, 'start'])->middleware('throttle:5,1,connection-start');
    Route::get('/connection', [ConnectionController::class, 'show']);
    Route::post('/connection/confirm', [ConnectionController::class, 'confirm']);
    Route::delete('/connection', [ConnectionController::class, 'destroy']);
});
Route::middleware('computer:connected')->group(function (): void {
    Route::post('/check-ins', CheckInController::class);
    Route::get('/settings-changes', [SettingsChangesController::class, 'index']);
    Route::post('/settings-changes/{id}/answer', [SettingsChangesController::class, 'answer'])->where('id', '[1-9][0-9]{0,17}');
});
