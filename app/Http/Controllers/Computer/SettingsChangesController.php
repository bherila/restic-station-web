<?php

namespace App\Http\Controllers\Computer;

use App\Auth\Access;
use App\Computers\Settings;
use App\Http\Middleware\ComputerKey;
use App\Models\Computer;
use App\Models\SettingsChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** A computer asks what people want changed about it, and says what it did with that. */
final class SettingsChangesController
{
    /** Without those of people whom auth-manager keeps out now, or can't be asked about. They can come back, so theirs only wait. */
    public function index(Request $request, Access $access): JsonResponse
    {
        $changes = Settings::current($request->attributes->get('computer'))->filter(fn (SettingsChange $change): bool => $change->isOpen());
        // Each person once, because auth-manager may take its time.
        $let = $changes->pluck('asker')->unique('id')->filter($access->isCertain(...))->pluck('id')->all();

        return response()->json(['data' => $changes->filter(fn (SettingsChange $change): bool => in_array($change->asked_by, $let, true))->map(fn (SettingsChange $change): array => [
            'id' => $change->id,
            'setId' => $change->set_id,
            'basedOn' => $change->based_on,
            'askedAt' => $change->asked_at->toIso8601ZuluString(),
            'askedBy' => $change->asker->name,
            ...$change->wanted,
        ])->values()->all()]);
    }

    public function answer(Request $request, string $id): Response
    {
        $answer = $request->validate([
            'answer' => ['required', 'string', Rule::in([SettingsChange::WAITING, SettingsChange::APPLIED, SettingsChange::REFUSED])],
            'reason' => ['nullable', 'string', CheckInController::WORD],
        ]);
        DB::transaction(function () use ($request, $id, $answer): void {
            $computer = Computer::locked($request->attributes->get('computer'));
            abort_if($computer?->key_hash === null, ComputerKey::notConnected());
            Settings::answer($computer, SettingsChange::whereBelongsTo($computer)->lockForUpdate()->findOrFail($id), $answer['answer'], $answer['reason'] ?? null);
        }, attempts: 3);

        return response()->noContent();
    }
}
