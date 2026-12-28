<?php

namespace App\Computers;

use App\Models\Computer;
use App\Models\Run;
use Illuminate\Database\Eloquent\Collection;

/**
 * Copies that failed, and checks that found errors. A good last backup says nothing about either. The first
 * failure counts already, whatever emails someone wants.
 */
final class Failing
{
    /** @var array<string, Run> by computer id, kind, set id and destination id */
    private readonly array $last;

    /** @param  Collection<int, Computer>  $computers */
    public function __construct(Collection $computers)
    {
        $last = fn () => Run::selectRaw('max(id) as last')->whereIn('computer_id', $computers->modelKeys())->groupBy('computer_id', 'set_id', 'destination_id');
        // A skipped copy isn't a new result. When its destination stays away, it becomes overdue.
        $copies = $last()->where('kind', 'copy')->where('status', '!=', 'skipped')->pluck('last');
        $checks = $last()->aboutErrors()->pluck('last');

        // Not in one query: MariaDB would read the runs of every computer there is. Without the good ones, which
        // can be more than fit into memory.
        $this->last = Run::whereIn('computer_id', $computers->modelKeys())->whereIntegerInRaw('id', $copies->concat($checks))->where('status', '!=', 'success')->get()
            ->keyBy(fn (Run $run): string => "$run->computer_id $run->kind $run->set_id $run->destination_id")->all();
    }

    /** @return list<array{kind: string, destination: string, status: string, startedAt: string, problem: ?string}> */
    public function of(Computer $computer, array $set): array
    {
        $failing = [];
        foreach ($set['destinations'] as $destination) {
            foreach ($destination['primary'] ? ['check'] : ['copy', 'check'] as $kind) {
                $run = $this->last["$computer->id $kind ".strtolower($set['id'].' '.$destination['id'])] ?? null;
                if ($run !== null) {
                    $failing[] = ['kind' => $kind, 'destination' => $destination['label'], ...$run->summary()];
                }
            }
        }

        return $failing;
    }
}
