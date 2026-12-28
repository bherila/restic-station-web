<?php

namespace App\Computers;

use App\Models\Computer;
use App\Models\Run;
use Illuminate\Database\Eloquent\Builder;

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
                        'last' => ($last["$kind $where"] ?? null)?->summary(),
                        'lastGoodAt' => ($good["$kind $where"] ?? null)?->summary()['startedAt'],
                        'lastCheck' => ($last["check $where"] ?? null)?->summary(),
                    ];
                }, $set['destinations']),
            ];
        }, $computer->sets ?? []);
    }

    /**
     * The last ones that arrived, as everywhere: a clock that was once ahead must not hide what came after.
     *
     * @param  Builder<Run>  $runs
     * @return array<string, Run> by kind, set id and destination id
     */
    private static function last(Builder $runs): array
    {
        $ids = $runs->selectRaw('max(id)')->whereIn('kind', ['backup', 'copy', 'check'])->groupBy('kind', 'set_id', 'destination_id');

        return Run::whereIn('id', $ids)->get()->keyBy(fn (Run $run): string => "$run->kind $run->set_id $run->destination_id")->all();
    }
}
