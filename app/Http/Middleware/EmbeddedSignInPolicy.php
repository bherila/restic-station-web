<?php

namespace App\Http\Middleware;

use BWH\AuthManager\Support\Mount;
use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** What this app adds to auth-manager's own rules for the pages at /auth. */
final class EmbeddedSignInPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        // auth-manager's shortcut for its own development: without a password, as anyone, when APP_ENV is
        // local and the request comes from this machine. Behind a proxy here, every request does.
        abort_if($request->routeIs(Mount::ROUTE_NAME_PREFIX.'login.dev*'), 404);

        // The pages have a script inside them, which the console's own policy refuses. The nonce lets
        // that one run and no other. Not through the facade, which may hold the console's Vite.
        $nonce = app(Vite::class)->useCspNonce();
        $response = $next($request);

        // Without form-action, which would also stop the way back to another app that signs in here.
        // Some pages have their styles inside them, such as those behind links in emails.
        if (! app()->isLocal()) {
            $response->headers->set('Content-Security-Policy', "default-src 'none'; script-src 'self' 'nonce-{$nonce}'; "
                ."style-src 'self' 'unsafe-inline'; font-src 'self'; img-src 'self' data:; "
                ."connect-src 'self'; base-uri 'none'; frame-ancestors 'none'");
        }

        return $response;
    }
}
