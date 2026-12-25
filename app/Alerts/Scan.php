<?php

namespace App\Alerts;

use App\Models\Alert;
use App\Models\Computer;
use App\Models\Run;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Compares what one computer reported with the problems that are known, and writes down which ones
 * started and ended. It sends nothing.
 */
final class Scan
{
    /** How long a computer gets to report after this server was away. It may have tried in vain. */
    private const int HOURS_AFTER_A_BREAK = 24;

    public function computer(string $id, CarbonImmutable $watchingSince): void
    {
        DB::transaction(function () use ($id, $watchingSince): void {
            // Locked, so that no check-in changes it halfway.
            $computer = Computer::lockForUpdate()->find($id);
            if ($computer === null) {
                return;
            }

            $known = $computer->alerts()->get()->keyBy(fn (Alert $alert): string => (new Finding($alert->kind, null, $alert->set_id, $alert->destination_id))->key());
            $findings = [];
            foreach ($this->look($computer, $known->get((new Finding(Alert::SILENT, null))->key()), $watchingSince) as $finding) {
                $findings[$finding->key()] = $finding;
            }

            // Disconnected, no longer backed up there, or not something its owner wants to hear about.
            // That isn't solved, so nobody is told that it is.
            $known->diffKeys($findings)->each->delete();

            foreach ($findings as $key => $finding) {
                $this->note($computer, $finding, $known->get($key));
            }
        });
    }

    private function note(Computer $computer, Finding $finding, ?Alert $alert): void
    {
        if ($finding->wrong === true) {
            // It can come back before anyone was told that it had ended.
            $alert === null ? $computer->alerts()->create([
                'kind' => $finding->kind, 'set_id' => $finding->setId, 'destination_id' => $finding->destinationId,
                'problem' => $finding->problem,
            ]) : $alert->update(['solved_at' => null, 'problem' => $finding->problem]);
        } elseif ($finding->wrong === false && $alert !== null) {
            // Nothing to say about a problem that nobody heard of.
            $alert->mailed_at === null ? $alert->delete() : $alert->update(['solved_at' => $alert->solved_at ?? now()]);
        }
    }

    /** @return iterable<Finding> */
    private function look(Computer $computer, ?Alert $silence, CarbonImmutable $watchingSince): iterable
    {
        if ($computer->disconnected_at !== null) {
            return;
        }

        $owner = $computer->user;
        if ($owner->alert_silent) {
            yield from $this->silence($computer, $silence, $watchingSince);
        }
        foreach ($computer->sets ?? [] as $set) {
            foreach ($set['destinations'] as $destination) {
                $where = [strtolower($set['id']), strtolower($destination['id'])];
                if ($owner->alert_backup_failed) {
                    yield $this->backups($computer, $destination['primary'] ? Alert::BACKUP : Alert::COPY, ...$where);
                }
                if ($owner->alert_damaged) {
                    yield $this->checks($computer, ...$where);
                }
            }
        }
    }

    /** @return iterable<Finding> */
    private function silence(Computer $computer, ?Alert $known, CarbonImmutable $watchingSince): iterable
    {
        if ($computer->isOverdue()) {
            $fair = $watchingSince->addHours(self::HOURS_AFTER_A_BREAK)->isPast();
            yield new Finding(Alert::SILENT, $fair ? true : null);
        } elseif ($known === null || $computer->last_seen_at >= $known->created_at) {
            yield new Finding(Alert::SILENT, false);
        }
        // Otherwise someone chose a longer time. It is still silent, and that isn't "solved".
    }

    /** Two failures in a row start it, and one backup that worked ends it. */
    private function backups(Computer $computer, string $kind, string $setId, string $destinationId): Finding
    {
        $last = $this->runs($computer, $kind, $setId, $destinationId)
            // Not "skipped", when something else was running, and no word from a newer computer.
            ->whereIn('status', ['success', 'warning', 'failed'])->limit(2)->get(['status', 'problem']);

        $wrong = match (true) {
            $computer->more_runs || $last->isEmpty() => null,
            $last[0]->status !== 'failed' => false,
            $last->count() === 2 && $last[1]->status === 'failed' => true,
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
