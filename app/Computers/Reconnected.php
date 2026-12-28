<?php

namespace App\Computers;

use App\Models\Computer;
use App\Models\Run;

/**
 * A computer that is connected again gets a new key, and is a new one here. It then sends its whole history
 * once more, oldest first. If a disconnected computer of the same person begins with exactly that, it is this
 * one. Its history goes on here, and nothing is listed twice.
 *
 * One run in common proves nothing: its id is only the second, the kind and a part of the set's id, which
 * computers with the same configuration share. When in doubt, both stay as they are.
 */
final class Reconnected
{
    private const array SAME = ['kind', 'set_id', 'destination_id', 'started_at', 'ended_at', 'files_new', 'files_changed', 'bytes_added'];

    /** @param  list<array<string, mixed>>  $runs  that this computer reports now, as they are stored. Call it with the computer locked. */
    public static function goOn(Computer $computer, array $runs): void
    {
        if ($runs === [] || $computer->runs()->exists()) {
            return;
        }

        $candidates = Computer::where('user_id', $computer->user_id)->whereNotNull('disconnected_at')
            ->whereHas('runs', fn ($query) => $query->where('run_id', $runs[0]['run_id']))->latest('disconnected_at')->latest('id')->pluck('id');
        $same = $candidates->first(fn (string $id): bool => self::beginsWith($id, $runs));
        // Someone else may have been faster: deleted with the account, or taken by another computer.
        $old = $same === null ? null : Computer::lockForUpdate()->find($same);
        if ($old === null) {
            return;
        }

        Run::where('computer_id', $old->id)->toBase()->update(['computer_id' => $computer->id]);
        $computer->silent_after_days ??= $old->silent_after_days;
        $old->delete();
    }

    /** @param  list<array<string, mixed>>  $runs */
    private static function beginsWith(string $id, array $runs): bool
    {
        $known = Run::where('computer_id', $id)->whereIn('run_id', array_column($runs, 'run_id'))->toBase()->get()->keyBy('run_id');
        foreach ($runs as $number => $run) {
            $before = $known->get($run['run_id']);
            if ($before === null) {
                // What happened since. Everything that is known has to come before it.
                return $number === $known->count();
            }
            foreach (self::SAME as $what) {
                if ($run[$what] != $before->$what) {
                    return false;
                }
            }
        }

        return true;
    }
}
