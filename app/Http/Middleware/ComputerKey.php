<?php

namespace App\Http\Middleware;

use App\Computers\Connections;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Every request from a computer carries the key it made for itself. Long enough that nobody guesses it. */
final class ComputerKey
{
    public function handle(Request $request, Closure $next, string $needed = 'key'): Response
    {
        $key = (string) $request->bearerToken();
        // Not "not_connected", which makes a computer give up its key: a proxy may have dropped it.
        abort_if(preg_match('/^rsc_[A-Za-z0-9_-]{43}$/D', $key) !== 1, self::refuse('No usable key in the Authorization header.', 'no_key'));
        $request->attributes->set('key', $key);

        if ($needed === 'connected') {
            $computer = app(Connections::class)->computer($key);
            abort_if($computer === null, self::notConnected());
            $request->attributes->set('computer', $computer);
        }

        return $next($request);
    }

    /** Only for a whole key that opens nothing. The computer then stops reporting for good. */
    public static function notConnected(): Response
    {
        return self::refuse('This computer is not connected.', 'not_connected');
    }

    private static function refuse(string $message, string $code): Response
    {
        return response()->json(['message' => $message, 'code' => $code], 401);
    }
}
