<?php

namespace App\Http\Controllers;

use BWH\Auth\Http\Controllers\RelyingPartyLoginController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Signing in and out through auth-manager. auth-laravel decides which account a sign-in reaches. */
final class SignInController extends RelyingPartyLoginController
{
    /** Signing out is an API call, so the app gets the address to go to, not a redirect. */
    protected function logoutResponse(Request $request, RedirectResponse $redirect): JsonResponse
    {
        return response()->json(['data' => ['redirect' => $redirect->getTargetUrl()]]);
    }
}
