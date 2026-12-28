<?php

namespace App\Computers;

use App\Models\Change;
use App\Models\Computer;
use App\Models\ConnectionRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Connecting a computer takes three steps, and both sides have to agree:
 *
 * 1. The computer makes its own key and asks for a code (start).
 * 2. A signed-in person types the code in (claim).
 * 3. The computer shows who that was, and someone there says yes (confirm).
 *
 * The key never comes back out of here, so no answer that gets lost can lose it, and every
 * step can be repeated.
 */
final class Connections
{
    public const int MINUTES = 15;

    /** No vowels, so no words, and nothing that is easily misread over the phone. */
    private const string ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    private const int CODE_LENGTH = 8;

    private const int MOST_WAITING = 5000;

    /**
     * @param  array{name: string, platform: string, version: string}  $computer
     * @return array{string, ConnectionRequest} the code to show, and the request
     */
    public function start(string $key, array $computer): array
    {
        ConnectionRequest::where('expires_at', '<', now()->subDay())->delete();
        $others = ConnectionRequest::where('expires_at', '>', now())->where('key_hash', '!=', self::hash($key));
        abort_if($others->count() >= self::MOST_WAITING, 503, 'Too many computers are waiting. Try again in 15 minutes.');
        abort_if(Computer::where('key_hash', self::hash($key))->exists(), 409, 'This key is already in use.');

        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        // Asking again with the same key replaces its code, unless a person already used it.
        $request = DB::transaction(function () use ($key, $computer, $code): ConnectionRequest {
            $existing = ConnectionRequest::where('key_hash', self::hash($key))->lockForUpdate()->first();
            abort_if($existing?->user_id !== null, 409, 'This key is already in use.');
            $existing?->delete();

            return ConnectionRequest::create([
                ...$computer,
                'key_hash' => self::hash($key),
                'code_hash' => self::hash($code),
                'expires_at' => now()->addMinutes(self::MINUTES),
            ]);
        });

        return [substr($code, 0, 4).'-'.substr($code, 4), $request];
    }

    /** A computer still waiting for its code to be typed in, or one this person already claimed. */
    public function find(User $person, string $code): ?ConnectionRequest
    {
        return ConnectionRequest::where('code_hash', self::codeHash($code))
            ->where('expires_at', '>', now())
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $person->id))
            ->first();
    }

    public function claim(User $person, string $code): ?ConnectionRequest
    {
        // One statement, so of two people typing the same code only one gets it.
        ConnectionRequest::where('code_hash', self::codeHash($code))
            ->where('expires_at', '>', now())
            ->whereNull('user_id')
            ->update(['user_id' => $person->id, 'expires_at' => now()->addMinutes(self::MINUTES)]);

        return ConnectionRequest::where('code_hash', self::codeHash($code))->where('user_id', $person->id)
            ->where('expires_at', '>', now())->first();
    }

    /** The request this key started, while it can still lead anywhere. */
    public function forKey(string $key): ?ConnectionRequest
    {
        return ConnectionRequest::with('user')->where('key_hash', self::hash($key))
            ->whereNull('computer_id')->where('expires_at', '>', now())->first();
    }

    /** The computer said yes. Asking again gives the same computer, however much later. */
    public function confirm(string $key): ?Computer
    {
        return DB::transaction(function () use ($key): ?Computer {
            // Locked first here and in end(), so the two can't both succeed.
            $request = ConnectionRequest::where('key_hash', self::hash($key))->lockForUpdate()->first();
            $computer = $this->computer($key);
            if ($computer !== null || $request === null || $request->computer_id !== null || $request->expires_at->isPast()) {
                return $computer;
            }
            abort_if($request->user_id === null, 409, 'Nobody has typed the code in yet.');
            // Their account may just have been closed.
            $person = User::lockForUpdate()->find($request->user_id);
            if ($person === null) {
                return null;
            }

            $computer = Computer::create([
                'user_id' => $request->user_id,
                'key_hash' => $request->key_hash,
                ...$request->only(['name', 'platform', 'version']),
            ]);
            $request->update(['computer_id' => $computer->id]);
            Change::note(Change::CONNECTED, $person, $person, computer: $computer->name);

            return $computer;
        }, attempts: 3);
    }

    /** The computer disconnects itself, or says no while it is still being connected. */
    public function end(string $key): void
    {
        DB::transaction(function () use ($key): void {
            ConnectionRequest::where('key_hash', self::hash($key))->delete();
            // Reads what a confirm that just finished wrote, which a plain read would miss on MariaDB.
            $computer = Computer::where('key_hash', self::hash($key))->lockForUpdate()->first();
            if ($computer?->disconnect()) {
                Change::note(Change::DISCONNECTED, null, $computer->user, computer: $computer->name);
            }
        }, attempts: 3);
    }

    public function computer(string $key): ?Computer
    {
        return Computer::with('user')->where('key_hash', self::hash($key))->first();
    }

    /** People type codes in lower case, with spaces or without the dash. */
    private static function codeHash(string $code): string
    {
        return self::hash(preg_replace('/[^A-Z]/', '', strtoupper($code)) ?? '');
    }

    private static function hash(string $value): string
    {
        return hash('sha256', $value);
    }
}
