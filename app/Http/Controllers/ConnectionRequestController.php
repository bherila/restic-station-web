<?php

namespace App\Http\Controllers;

use App\Computers\Connections;
use App\Models\ConnectionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The person's side of connecting a computer: type its code, check it is the right one, add it. */
final readonly class ConnectionRequestController
{
    private const string UNKNOWN = 'No computer is waiting with this code. Codes last 15 minutes.';

    public function __construct(private Connections $connections) {}

    public function find(Request $request): JsonResponse
    {
        return $this->answer($this->connections->find($request->user(), $this->code($request)));
    }

    public function claim(Request $request): JsonResponse
    {
        return $this->answer($this->connections->claim($request->user(), $this->code($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->answer(ConnectionRequest::whereKey($id)->where('user_id', $request->user()->id)->first());
    }

    private function code(Request $request): string
    {
        return $request->validate(['code' => ['required', 'string', 'max:40']])['code'];
    }

    private function answer(?ConnectionRequest $connection): JsonResponse
    {
        abort_if($connection === null, 404, self::UNKNOWN);

        return response()->json(['data' => [
            'id' => $connection->id,
            'name' => $connection->name,
            'platform' => $connection->platform,
            'version' => $connection->version,
            'askedAt' => $connection->created_at->toIso8601ZuluString(),
            'status' => match (true) {
                $connection->computer_id !== null => 'connected',
                $connection->expires_at->isPast() => 'expired',
                $connection->user_id !== null => 'claimed',
                default => 'waiting',
            },
        ]]);
    }
}
