<?php

namespace App\Computers;

use App\Models\Computer;
use App\Models\Run;

/**
 * A computer that is connected again gets a new key, and is a new one here. It then sends its whole history
 * once more, oldest first. If that is how the history of a disconnected computer of the same person begins, it
 * is this one. Its history goes on here, and nothing is listed twice.
 *
 * One run in common proves nothing: its id is only the second, the kind and a part of the set's id, which
 * computers with the same configuration share. When in doubt, both stay as they are.
 */
final class Reconnected
{
    private const array SAME = ['group_id', 'trigger', 'kind', 'set_id', 'destination_id', 'started_at', 'ended_at', 'files_new', 'files_changed', 'bytes_added'];

    /** @param  list<array<string, mixed>>  $runs  that this computer reports now, as they are stored. Call it with the computer locked. */
    public static function goOn(Computer $computer, array $runs): void
    {
        if ($runs === [] || $computer->runs()->exists()) {
            return;
        }

        $candidates = Computer::where('user_id', $computer->user_id)->whereNotNull('disconnected_at')
            ->whereHas('runs', fn ($query) => $query->where('run_id', $runs[0]['run_id']))->latest('disconnected_at')->latest('id')->pluck('id');
        $same = $candidates->first(fn (string $id): bool => self::beginsWith($id, $runs, whole: ! $computer->more_runs));
        // Someone else may have been faster: deleted with the account, or taken by another computer.
        $old = $same === null ? null : Computer::lockForUpdate()->find($same);
        if ($old === null) {
            return;
        }

        Run::where('computer_id', $old->id)->toBase()->update(['computer_id' => $computer->id]);
        $computer->silent_after_days ??= $old->silent_after_days;
        // What was overdue still is, until it succeeds. The rest is about contact that has ended.
        $computer->work = [...$computer->work ?? [], ...array_filter($old->work ?? [], fn (array $work): bool => $work['late'])];
        $old->delete();
    }

    /**
     * Whether the report is where the old history begins, or all of it and then something new. A computer only
     * ever adds to its history, so if this is the whole one, nothing of the old one can be missing. The order isn't compared: a run that it corrects comes later the next time.
     *
     * @param  list<array<string, mixed>>  $runs
     */
    private static function beginsWith(string $id, array $runs, bool $whole): bool
    {
        $before = Run::where('computer_id', $id)->toBase()->orderBy('id')->limit(count($runs))->get(['run_id', ...self::SAME])->keyBy('run_id');
        foreach ($runs as $number => $run) {
            $known = $before->get($run['run_id']);
            if ($known === null) {
                return $number === $before->count();
            }
            foreach (self::SAME as $what) {
                // As text, because the database can give numbers so. An unknown one is empty then, and not zero.
                if ((string) $known->$what !== (string) $run[$what]) {
                    return false;
                }
            }
        }

        return ! $whole || Run::where('computer_id', $id)->count() === count($runs);
    }
}
