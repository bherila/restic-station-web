<?php

namespace App\Computers;

use App\Models\Computer;
use App\Models\Run;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** What the page of one computer shows about its backup sets, beyond the list of all computers. */
final class Details
{
    /**
     * @param  non-empty-list<int>  $dayStarts  when each day began, in seconds since 1970, today last
     * @return list<array<string, mixed>> in the order of the computer's sets
     */
    public static function sets(Computer $computer, array $dayStarts): array
    {
        $days = self::days($computer, $dayStarts);
        $last = self::last($computer->runs()->getQuery());
        $good = self::last($computer->runs()->getQuery()->where('status', 'success'));

        return array_map(function (array $set) use ($days, $last, $good): array {
            $id = strtolower($set['id']);

            return [
                'schedule' => ['kind' => $set['schedule']['kind'], ...array_map(
                    fn (string $part): ?int => isset($set['schedule'][$part]) ? (int) $set['schedule'][$part] : null,
                    ['minutes' => 'minutes', 'minute' => 'minute', 'hour' => 'hour', 'weekday' => 'weekday'],
                )],
                'nextDue' => $set['nextDue'] ?? null,
                'days' => $days($id),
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

    /**
     * @param  non-empty-list<int>  $dayStarts
     * @return callable(string): list<string> for a set id
     */
    private static function days(Computer $computer, array $dayStarts): callable
    {
        $starts = array_map(CarbonImmutable::createFromTimestampUTC(...), $dayStarts);
        $today = array_key_last($starts);

        // Counted by the database: a set can run every few minutes.
        $day = 'case '.implode(' ', array_map(fn (int $number): string => "when listed_at >= ? then $number", array_reverse(array_keys($starts)))).' end';
        Run::listOlder([$computer->id]);
        $good = [];
        $rows = $computer->runs()->where('kind', 'backup')->where('listed_at', '>=', self::stored($starts[0]))
            ->selectRaw("set_id, $day as on_day, sum(case when status = 'success' then 1 else 0 end) as good", array_map(self::stored(...), array_reverse($starts)))
            ->groupBy('set_id', 'on_day')->toBase()->get();
        foreach ($rows as $row) {
            $good[$row->set_id][(int) $row->on_day] = (int) $row->good > 0;
        }

        // Without a backup on a day, it matters whether we would know of one. Only a report tells: a computer
        // can say that the next one comes in days. Today isn't over, so a report of today is enough. When the
        // computer can't read its own history, it reports that without saying what is missing.
        $complete = ! $computer->more_runs && ! $computer->partial_configuration;
        $connected = $computer->state() === 'connected';
        $known = fn (int $day): bool => $complete && ($day === $today
            ? $connected && $computer->last_seen_at?->gte($starts[$day])
            : (bool) $computer->last_seen_at?->gte($starts[$day + 1]));

        return fn (string $setId): array => array_map(fn (int $day): string => match ($good[$setId][$day] ?? null) {
            true => 'good',
            false => 'not_good',
            null => $known($day) ? 'none' : 'unknown',
        }, array_keys($starts));
    }

    private static function stored(CarbonImmutable $time): string
    {
        return $time->toDateTimeString();
    }
}
