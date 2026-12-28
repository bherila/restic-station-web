<?php

namespace App\Computers;

use App\Models\Computer;
use App\Models\Run;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/** How each of the last days went for the backup sets of some computers. */
final class Days
{
    /** @var non-empty-list<CarbonImmutable> */
    private readonly array $starts;

    /** @var array<string, array<int, bool>> whether a backup went well, by computer and set id and day; only days with one */
    private readonly array $good;

    /**
     * @param  Collection<int, Computer>  $computers
     * @param  non-empty-list<int>  $dayStarts  when each day began, in seconds since 1970, today last
     */
    public function __construct(Collection $computers, array $dayStarts)
    {
        $this->starts = array_map(CarbonImmutable::createFromTimestampUTC(...), $dayStarts);

        // Counted by the database: a set can run every few minutes.
        $day = 'case '.implode(' ', array_map(fn (int $number): string => "when listed_at >= ? then $number", array_reverse(array_keys($this->starts)))).' end';
        Run::listOlder($computers->modelKeys());
        $good = [];
        $rows = Run::whereIn('computer_id', $computers->modelKeys())->where('kind', 'backup')->where('listed_at', '>=', self::stored($this->starts[0]))
            ->selectRaw("computer_id, set_id, $day as on_day, sum(case when status = 'success' then 1 else 0 end) as good", array_map(self::stored(...), array_reverse($this->starts)))
            ->groupBy('computer_id', 'set_id', 'on_day')->toBase()->get();
        foreach ($rows as $row) {
            $good["$row->computer_id $row->set_id"][(int) $row->on_day] = (int) $row->good > 0;
        }
        $this->good = $good;
    }

    /** @return list<string> one for each day */
    public function of(Computer $computer, string $setId): array
    {
        $good = $this->good[$computer->id.' '.strtolower($setId)] ?? [];

        return array_map(fn (int $day): string => match ($good[$day] ?? null) {
            true => 'good',
            false => 'not_good',
            null => $this->wouldKnow($computer, $day) ? 'none' : 'unknown',
        }, array_keys($this->starts));
    }

    /**
     * Without a backup on a day, it matters whether we would know of one. Only a report tells: a computer can say
     * that the next one comes in days. Today isn't over, so a report of today is enough. When the computer can't
     * read its own history, it reports that without saying what is missing.
     */
    private function wouldKnow(Computer $computer, int $day): bool
    {
        if ($computer->more_runs || $computer->partial_configuration) {
            return false;
        }

        return $day === array_key_last($this->starts)
            ? $computer->state() === 'connected' && $computer->last_seen_at?->gte($this->starts[$day])
            : (bool) $computer->last_seen_at?->gte($this->starts[$day + 1]);
    }

    private static function stored(CarbonImmutable $time): string
    {
        return $time->toDateTimeString();
    }
}
