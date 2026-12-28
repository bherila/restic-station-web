<?php

namespace App\Computers;

use App\Models\Computer;
use App\Models\Run;
use Carbon\CarbonImmutable;

/**
 * Observe at check-in, never infer missed work merely from time passing on the server.
 * Keep only the current inventory. The alert scanner owns any unresolved notifications.
 *
 * Work that is "late" stays late until it succeeds or nothing is due any more. A gap in contact or a
 * report that says too little is no reason to call it fine.
 */
final class Overdue
{
    private const int GRACE_SECONDS = 7200;

    /** Whether its last report lets us notice anything newly overdue. */
    public static function canJudge(Computer $computer): bool
    {
        return ! $computer->partial_configuration && ! $computer->more_runs && $computer->next_contact_by !== null
            && abs($computer->clock_ahead_seconds) <= 600;
    }

    public static function observe(Computer $computer, bool $continuous): array
    {
        // A computer can correct its clock after sending a run dated years ahead. Exclude those
        // runs before taking the latest id so an earlier, credible success still counts.
        $sent = $computer->last_seen_at->addSeconds($computer->clock_ahead_seconds);
        $latest = Run::selectRaw('max(id)')->where('computer_id', $computer->id)
            ->whereIn('kind', ['backup', 'copy'])->where('status', 'success')
            ->where('started_at', '<=', $sent)
            ->groupBy('set_id', 'destination_id', 'kind');
        $successes = Run::whereIn('id', $latest)->get()
            ->keyBy(fn (Run $run) => "$run->kind $run->set_id $run->destination_id");

        // A computer can also correct a success that wasn't one.
        $known = array_filter($computer->work ?? [], fn (array $before, string $key): bool => ($successes->get($key)?->id ?? 0) <= ($before['successId'] ?? 0),
            ARRAY_FILTER_USE_BOTH);
        $late = array_filter($known, fn (array $before): bool => $before['late']);
        if (! self::canJudge($computer)) {
            // It still says what is scheduled. What it doesn't list is gone, unless the list isn't complete.
            $scheduled = self::scheduled($computer);

            return array_filter($late, fn (string $key): bool => $scheduled[$key] ?? $computer->partial_configuration, ARRAY_FILTER_USE_KEY);
        }

        $previous = $continuous ? $known : $late;
        $now = $computer->last_seen_at->getTimestamp();
        $work = [];
        foreach ($computer->sets as $set) {
            // An inactive schedule cannot miss work, but a new success can still resolve an alert.
            $scheduled = self::isScheduled($set);
            $primaries = array_filter($set['destinations'], fn ($d) => $d['primary']);
            if (count($primaries) !== 1) {
                continue;
            }
            $id = strtolower($set['id']);
            $primary = $successes->get("backup $id ".strtolower(reset($primaries)['id']));
            $due = isset($set['nextDue']) ? CarbonImmutable::parse($set['nextDue'])->getTimestamp() : null;
            foreach ($set['destinations'] as $destination) {
                $key = self::key($set, $destination);
                $last = $successes->get($key);
                $before = $previous[$key] ?? null;
                $wasLate = $before['late'] ?? false;

                $missing = $destination['primary']
                    // A computer moves the due time as soon as it starts, and back if nothing came of it.
                    ? (($wasLate && $set['running'])
                        || ($due !== null && $due <= $sent->timestamp && ($last === null || $last->started_at->timestamp < $due))
                        || ($last === null && ($set['firstBackupOverdue'] ?? false)))
                    // Being reachable again isn't a copy yet.
                    : ($wasLate || (($destination['reachable'] ?? null) === false && $primary?->trigger === 'scheduled'
                        && $primary->id > ($last?->id ?? 0)));

                // A long-running backup isn't a missed backup. A mirror may stay offline through
                // several backups, but no new problem is announced while a run is in progress.
                if (! $scheduled || ($set['running'] && $destination['primary'] && ! $wasLate)) {
                    $missing = false;
                }
                $since = $missing ? ($before['since'] ?? $now) : null;
                $first = $missing ? ($before['firstPrimary'] ?? $primary?->id) : null;
                $work[$key] = [
                    'since' => $since, 'firstPrimary' => $first,
                    'successId' => $last?->id, 'lastSuccessAt' => $last?->started_at->toIso8601ZuluString(),
                    'late' => $since !== null && ($wasLate
                        || ($now - $since >= self::GRACE_SECONDS && ! $set['running'] && ($destination['primary'] || $primary->id !== $first))),
                ];
            }
        }

        return $work;
    }

    private static function isScheduled(array $set): bool
    {
        return in_array($set['schedule']['kind'], ['everyMinutes', 'hourly', 'daily', 'weekly'], true);
    }

    /** @return array<string, bool> for all that the computer lists */
    private static function scheduled(Computer $computer): array
    {
        $scheduled = [];
        foreach ($computer->sets ?? [] as $set) {
            foreach ($set['destinations'] as $destination) {
                $scheduled[self::key($set, $destination)] = self::isScheduled($set);
            }
        }

        return $scheduled;
    }

    private static function key(array $set, array $destination): string
    {
        return ($destination['primary'] ? 'backup ' : 'copy ').strtolower($set['id'].' '.$destination['id']);
    }

    public function __construct(private readonly array $work) {}

    /** @return list<array<string, mixed>> nothing while a run is in progress, which may be the one that is missing */
    public function summary(array $set): array
    {
        if ($set['running']) {
            return [];
        }

        $late = [];
        $work = $this->work;
        foreach ($set['destinations'] as $destination) {
            $kind = $destination['primary'] ? 'backup' : 'copy';
            $key = self::key($set, $destination);
            if ($work[$key]['late'] ?? false) {
                $late[] = ['kind' => $kind, 'destination' => $destination['label'], 'lastSuccessAt' => $work[$key]['lastSuccessAt']];
            }
        }

        return $late;
    }
}
