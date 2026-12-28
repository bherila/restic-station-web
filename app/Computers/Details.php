<?php

namespace App\Computers;

use App\Models\Computer;
use App\Models\Run;
use App\Models\SettingsChange;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use stdClass;

/** What the page of one computer shows about its backup sets, beyond the list of all computers. */
final class Details
{
    /** @return list<array<string, mixed>> in the order of the computer's sets */
    public static function sets(Computer $computer, Days $days, User $viewer): array
    {
        $last = self::last($computer->runs()->getQuery());
        $good = self::last($computer->runs()->getQuery()->where('status', 'success'));

        $changes = Settings::current($computer);

        return array_map(function (array $set) use ($computer, $days, $last, $good, $changes, $viewer): array {
            $id = strtolower($set['id']);

            return [
                'schedule' => self::schedule($set['schedule']),
                'nextDue' => $set['nextDue'] ?? null,
                'days' => $days->of($computer, $id),
                'settings' => isset($set['settings']) ? [
                    'version' => $set['settings']['version'],
                    'folders' => $set['settings']['folders'],
                    'keep' => self::keep($set['settings']['keep']),
                    'changeable' => array_values(array_intersect(Settings::CHANGEABLE, $set['settings']['changeable'])),
                ] : null,
                'change' => self::change($changes->get($id), $viewer),
                'destinations' => array_map(function (array $destination) use ($id, $last, $good): array {
                    $where = $id.' '.strtolower($destination['id']);
                    $kind = $destination['primary'] ? 'backup' : 'copy';

                    return [
                        'id' => $destination['id'],
                        'label' => $destination['label'],
                        'primary' => $destination['primary'],
                        'reachable' => $destination['reachable'] ?? null,
                        'last' => self::summary($last["$kind $where"] ?? null),
                        'lastGoodAt' => self::summary($good["$kind $where"] ?? null)['startedAt'] ?? null,
                        'lastCheck' => self::summary($last["check $where"] ?? null),
                    ];
                }, $set['destinations']),
            ];
        }, $computer->sets ?? []);
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @return array<string, mixed>
     */
    private static function schedule(array $schedule): array
    {
        return ['kind' => $schedule['kind'], ...self::numbers($schedule, ['minutes', 'minute', 'hour', 'weekday'])];
    }

    /**
     * @param  array<string, mixed>  $keep
     * @return array<string, ?int>
     */
    private static function keep(array $keep): array
    {
        return self::numbers($keep, Settings::KEEP);
    }

    /**
     * @param  array<string, mixed>  $from
     * @param  list<string>  $parts
     * @return array<string, ?int>
     */
    private static function numbers(array $from, array $parts): array
    {
        return array_combine($parts, array_map(fn (string $part): ?int => isset($from[$part]) ? (int) $from[$part] : null, $parts));
    }

    /** @return ?array<string, mixed> what was asked for, and what became of it. Only what would change is in it. */
    private static function change(?SettingsChange $change, User $viewer): ?array
    {
        $wanted = $change?->wanted;

        return $change === null ? null : [
            'id' => $change->id,
            'status' => $change->status,
            'reason' => $change->reason,
            'askedAt' => $change->asked_at->toIso8601ZuluString(),
            'askedBy' => ['name' => $change->asker->name ?? '', 'you' => $change->asked_by === $viewer->id],
            'answeredAt' => $change->answered_at?->toIso8601ZuluString(),
            'name' => $wanted['name'] ?? null,
            'folders' => $wanted['folders'] ?? null,
            'schedule' => isset($wanted['schedule']) ? self::schedule($wanted['schedule']) : null,
            'keep' => isset($wanted['keep']) ? self::keep($wanted['keep']) : null,
        ];
    }

    /**
     * The last ones that arrived, as everywhere: a clock that was once ahead must not hide what came after.
     *
     * @param  Builder<Run>  $runs
     * @return array<string, stdClass> by kind, set id and destination id. A computer can have 10,000 destinations, and as many models don't fit into memory.
     */
    private static function last(Builder $runs): array
    {
        $ids = $runs->selectRaw('max(id)')->whereIn('kind', ['backup', 'copy', 'check'])->groupBy('kind', 'set_id', 'destination_id');

        $last = [];
        foreach (Run::whereIn('id', $ids)->toBase()->select('kind', 'set_id', 'destination_id', 'status', 'started_at', 'problem')->cursor() as $run) {
            $last["$run->kind $run->set_id $run->destination_id"] = (object) ['status' => $run->status, 'started_at' => $run->started_at, 'problem' => $run->problem];
        }

        return $last;
    }

    /** @return ?array{status: string, startedAt: string, problem: ?string} */
    private static function summary(?stdClass $run): ?array
    {
        return $run === null ? null : (new Run)->newFromBuilder($run)->summary();
    }
}
