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
        abort_if(preg_match('/^rsc_[A-Za-z0-9_-]{43}$/D', $key) !== 1, self::notConnected());
        $request->attributes->set('key', $key);

        if ($needed === 'connected') {
            $computer = app(Connections::class)->computer($key);
            abort_if($computer === null, self::notConnected());
            $request->attributes->set('computer', $computer);
        }

        return $next($request);
    }

    /** The code tells a computer apart from any other 401 on the way here, such as a proxy's. */
    public static function notConnected(): Response
    {
        return response()->json(['message' => 'This computer is not connected.', 'code' => 'not_connected'], 401);
    }
}
