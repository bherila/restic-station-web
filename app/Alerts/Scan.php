<?php

namespace App\Alerts;

use App\Models\Alert;
use App\Models\Computer;
use App\Models\Run;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Compares what one computer reported with the problems that are known, and writes down which ones
 * started and ended. It sends nothing.
 */
final class Scan
{
    /** @param  bool  $silenceCounts  see Watch::look() */
    public function computer(string $id, bool $silenceCounts): void
    {
        DB::transaction(function () use ($id, $silenceCounts): void {
            // Locked, so that no check-in changes it halfway.
            $computer = Computer::lockForUpdate()->find($id);
            if ($computer === null) {
                return;
            }

            $known = $computer->alerts()->get()->keyBy(fn (Alert $alert): string => (new Finding($alert->kind, null, $alert->set_id, $alert->destination_id))->key());
            $findings = [];
            foreach ($this->look($computer, $known, $silenceCounts) as $finding) {
                $findings[$finding->key()] = $finding;
            }

            // Disconnected, no longer backed up there, or not something its owner wants to hear about.
            // That isn't solved, so nobody is told that it is.
            foreach ($known->diffKeys($findings) as $alert) {
                if ($computer->disconnected_at === null && $computer->partial_configuration && match ($alert->kind) {
                    Alert::BACKUP, Alert::COPY, Alert::LATE_BACKUP, Alert::LATE_COPY => $computer->user->alert_backup_failed,
                    Alert::DAMAGED => $computer->user->alert_damaged,
                    default => false,
                }) {
                    // Its set or destination may simply have been omitted.
                    continue;
                }
                $alert->delete();
            }

            foreach ($findings as $key => $finding) {
                $this->note($computer, $finding, $known->get($key));
            }
        });
    }

    private function note(Computer $computer, Finding $finding, ?Alert $alert): void
    {
        if ($finding->wrong === true) {
            // It can come back before anyone was told that it had ended.
            $details = ['problem' => $finding->problem, 'success_id' => $finding->successId, 'success_at' => $finding->lastSuccessAt];
            $alert === null ? $computer->alerts()->create([
                'kind' => $finding->kind, 'set_id' => $finding->setId, 'destination_id' => $finding->destinationId,
                ...$details,
            ]) : $alert->update(['solved_at' => null, ...$details]);
        } elseif ($finding->wrong === false && $alert !== null) {
            // Nothing to say about a problem that nobody heard of.
            $alert->mailed_at === null ? $alert->delete() : $alert->update(['solved_at' => $alert->solved_at ?? now()]);
        }
    }

    /**
     * @param  Collection<string, Alert>  $known
     * @return iterable<Finding>
     */
    private function look(Computer $computer, Collection $known, bool $silenceCounts): iterable
    {
        if ($computer->disconnected_at !== null) {
            return;
        }

        $owner = $computer->user;
        if ($owner->alert_silent) {
            yield $this->silence($computer, $known, $silenceCounts);
        }
        $work = $computer->work;
        foreach ($computer->sets ?? [] as $set) {
            foreach ($set['destinations'] as $destination) {
                $where = [strtolower($set['id']), strtolower($destination['id'])];
                if ($owner->alert_backup_failed) {
                    $kind = $destination['primary'] ? Alert::BACKUP : Alert::COPY;
                    yield $this->backups($computer, $known, $kind, ...$where);

                    $late = $destination['primary'] ? Alert::LATE_BACKUP : Alert::LATE_COPY;
                    $evidence = $work[$kind.' '.implode(' ', $where)] ?? null;
                    $previous = $known->get((new Finding($late, null, ...$where))->key());
                    $wrong = match (true) {
                        $evidence === null || $computer->state() !== 'connected' => null,
                        $evidence['late'] => true,
                        $previous !== null && ($evidence['successId'] ?? 0) > ($previous->success_id ?? 0) => false,
                        default => null,
                    };
                    yield new Finding($late, $wrong, $where[0], $where[1], null,
                        $evidence['successId'] ?? null, $evidence['lastSuccessAt'] ?? null);
                }
                if ($owner->alert_damaged) {
                    yield $this->checks($computer, ...$where);
                }
            }
        }
    }

    /** @param  Collection<string, Alert>  $known */
    private function silence(Computer $computer, Collection $known, bool $counts): Finding
    {
        $silence = $known->get((new Finding(Alert::SILENT, null))->key());

        return new Finding(Alert::SILENT, match (true) {
            $computer->isOverdue() => $counts ? true : null,
            // Someone chose a longer time. It is still silent, and that isn't "solved".
            $silence?->mailed_at !== null && $computer->last_seen_at < $silence->created_at => null,
            default => false,
        });
    }

    /**
     * Two failures in a row start it, and one backup that worked ends it.
     *
     * @param  Collection<string, Alert>  $known
     */
    private function backups(Computer $computer, Collection $known, string $kind, string $setId, string $destinationId): Finding
    {
        $last = $this->runs($computer, $kind, $setId, $destinationId)
            // Not "skipped", when something else was running, and no word from a newer computer.
            ->whereIn('status', ['success', 'warning', 'failed'])->limit(2)->get(['status', 'problem']);

        $wrong = match (true) {
            $computer->more_runs || $last->isEmpty() => null,
            $last[0]->status !== 'failed' => false,
            $last->count() === 2 && $last[1]->status === 'failed' => true,
            // It worked once in between, but nobody was told, and now it fails again.
            $known->has((new Finding($kind, null, $setId, $destinationId))->key()) => true,
            default => null,
        };

        return new Finding($kind, $wrong, $setId, $destinationId, $last->first()?->problem);
    }

    /**
     * After a check that found something, a computer checks the same part again until it's fine. So
     * the next good check ends it. A check that couldn't run says nothing.
     */
    private function checks(Computer $computer, string $setId, string $destinationId): Finding
    {
        $last = $this->runs($computer, 'check', $setId, $destinationId)
            ->where(fn ($query) => $query->where('status', 'success')
                ->orWhere(fn ($query) => $query->where('status', 'failed')->where('problem', 'repository_errors')))
            ->first(['status', 'problem']);

        $wrong = $computer->more_runs || $last === null ? null : $last->status === 'failed';

        return new Finding(Alert::DAMAGED, $wrong, $setId, $destinationId, $last?->problem);
    }

    /** In the order they arrived, newest first: the computer's clock may have been wrong. */
    private function runs(Computer $computer, string $kind, string $setId, string $destinationId)
    {
        return Run::where('computer_id', $computer->id)->where('kind', $kind)->where('set_id', $setId)
            ->where('destination_id', $destinationId)->orderByDesc('id');
    }
}
