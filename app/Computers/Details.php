<?php

namespace App\Computers;

use App\Models\Computer;
use App\Models\Run;
use Illuminate\Database\Eloquent\Builder;
use stdClass;

/** What the page of one computer shows about its backup sets, beyond the list of all computers. */
final class Details
{
    /** @return list<array<string, mixed>> in the order of the computer's sets */
    public static function sets(Computer $computer, Days $days): array
    {
        $last = self::last($computer->runs()->getQuery());
        $good = self::last($computer->runs()->getQuery()->where('status', 'success'));

        return array_map(function (array $set) use ($computer, $days, $last, $good): array {
            $id = strtolower($set['id']);

            return [
                'schedule' => ['kind' => $set['schedule']['kind'], ...array_map(
                    fn (string $part): ?int => isset($set['schedule'][$part]) ? (int) $set['schedule'][$part] : null,
                    ['minutes' => 'minutes', 'minute' => 'minute', 'hour' => 'hour', 'weekday' => 'weekday'],
                )],
                'nextDue' => $set['nextDue'] ?? null,
                'days' => $days->of($computer, $id),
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
