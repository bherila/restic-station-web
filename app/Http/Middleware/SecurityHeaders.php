<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Names and messages that computers send are shown here, so scripts may come only from this site. */
final class SecurityHeaders
{
    private const string CONTENT_SECURITY_POLICY = "default-src 'none'; script-src 'self'; style-src 'self'; "
        ."font-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Vite's development server and Laravel's error page need scripts that this refuses. Only
        // auth-manager's pages at /auth come with a policy of their own (EmbeddedSignInPolicy).
        if (! app()->isLocal() && ! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', self::CONTENT_SECURITY_POLICY);
        }
        if (! $response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'same-origin');
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // auth-manager also asks for HTTPS on every subdomain. Inside this app, those aren't ours to decide.
        if ($response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        // A shared browser must not show the last person's computers after they sign out.
        if ($request->user() !== null) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
