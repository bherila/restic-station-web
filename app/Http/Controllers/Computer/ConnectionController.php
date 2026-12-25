<?php

namespace App\Http\Controllers\Computer;

use App\Computers\Connections;
use App\Computers\Text;
use App\Http\Middleware\ComputerKey;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** What a computer asks while it is being connected, and when it disconnects itself. */
final readonly class ConnectionController
{
    public function __construct(private Connections $connections) {}

    public function start(Request $request): JsonResponse
    {
        $computer = $request->validate([
            'name' => ['present', 'nullable', 'string'],
            'platform' => ['required', 'string', 'regex:/^[a-z]{1,30}$/D'],
            'version' => ['present', 'nullable', 'string'],
        ]);
        [$code, $connection] = $this->connections->start($request->attributes->get('key'), [
            'name' => Text::name($computer['name']),
            'platform' => $computer['platform'],
            'version' => Text::name($computer['version'], 50),
        ]);

        return response()->json(['data' => [
            'code' => $code,
            'enterAt' => rtrim(config('app.url'), '/').'/computers/add',
            'expiresAt' => $connection->expires_at->toIso8601ZuluString(),
        ]], 201);
    }

    public function show(Request $request): Response
    {
        $key = $request->attributes->get('key');
        // The request first. A confirm that finishes between the two reads is then still seen.
        $waiting = $this->connections->forKey($key);
        $computer = $this->connections->computer($key);
        if ($computer !== null) {
            return $this->answer('connected', $computer->user);
        }

        return match (true) {
            $waiting === null => ComputerKey::notConnected(),
            $waiting->user === null => $this->answer('waiting'),
            default => $this->answer('claimed', $waiting->user),
        };
    }

    public function confirm(Request $request): Response
    {
        $computer = $this->connections->confirm($request->attributes->get('key'));

        return $computer === null ? ComputerKey::notConnected() : $this->answer('connected', $computer->user);
    }

    public function destroy(Request $request): Response
    {
        // The same answer for a key that is already gone: either way it no longer works.
        $this->connections->end($request->attributes->get('key'));

        return response()->noContent();
    }

    private function answer(string $status, ?User $owner = null): JsonResponse
    {
        return response()->json(['data' => ['status' => $status, 'owner' => $owner?->only(['name', 'email'])]]);
    }
}
