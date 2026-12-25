<?php

use App\Http\Controllers\Computer\CheckInController;
use App\Http\Controllers\Computer\ConnectionController;
use Illuminate\Support\Facades\Route;

/*
 * The API for computers, under /api/computer/v1, described in docs/computer-api.yaml. No cookies
 * and no session: a computer sends its own key with every request.
 */
Route::middleware('computer')->group(function (): void {
    Route::post('/connection', [ConnectionController::class, 'start'])->middleware('throttle:10,1,connection-start');
    Route::get('/connection', [ConnectionController::class, 'show']);
    Route::post('/connection/confirm', [ConnectionController::class, 'confirm']);
    Route::delete('/connection', [ConnectionController::class, 'destroy']);
});
Route::post('/check-ins', CheckInController::class)->middleware('computer:connected');
