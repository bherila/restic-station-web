<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** One finished backup, copy, check or cleanup, as a computer reported it. */
#[Unguarded]
class Run extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['listed_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime'];
    }

    /**
     * Checks that say whether a repository has errors. One that couldn't run says nothing.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function aboutErrors(Builder $query): void
    {
        $query->where('kind', 'check')->where(fn (Builder $query) => $query->where('status', 'success')
            ->orWhere(fn (Builder $query) => $query->where('status', 'failed')->where('problem', 'repository_errors')));
    }

    /** @return array{status: string, startedAt: string, problem: ?string} */
    public function summary(): array
    {
        return ['status' => $this->status, 'startedAt' => $this->started_at->toIso8601ZuluString(), 'problem' => $this->problem];
    }

    /**
     * During an update of this server, the version before `listed_at` can still store runs without it. Gives those their place.
     *
     * @param  iterable<string>  $computerIds
     */
    public static function listOlder(iterable $computerIds): void
    {
        self::whereIn('computer_id', $computerIds)->whereNull('listed_at')->toBase()
            ->update(['listed_at' => DB::raw('case when started_at > created_at then created_at else started_at end')]);
    }
}
