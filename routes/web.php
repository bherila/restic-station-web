<?php

use App\Http\Controllers\SignInController;
use BWH\Auth\OAuth\OAuthClient;
use Illuminate\Support\Facades\Route;

Route::get('/sign-in', fn () => view('sign-in', ['ready' => OAuthClient::isConfigured()]))
    ->middleware('guest')->name('sign-in');

Route::get('/oauth/redirect', [SignInController::class, 'redirect'])
    ->middleware('throttle:20,1,oauth-redirect')->name('oauth.redirect');
Route::get('/oauth/callback', [SignInController::class, 'callback'])
    ->middleware('throttle:20,1,oauth-callback')->name('oauth.callback');

// Every other address is a screen that React draws, or its "not found" page. A file such as
// favicon.ico is not, or signing in would lead to it when a browser asked for it before.
Route::view('/{path?}', 'app')
    ->where('path', '(?!(?:api|auth|build|health|oauth|\.well-known)(?:/|$)|[^/]*\.[^/]*$).*')
    ->middleware('auth')->name('app');
