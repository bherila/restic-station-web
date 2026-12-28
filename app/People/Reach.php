<?php

namespace App\People;

use App\Models\Computer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Whose computers someone may see. Every address that leads to a computer asks here, so there is one
 * place that decides it. Asked anew for every request, so that a role that ends, ends at once.
 */
final class Reach
{
    /** @return Builder<User> without deleted accounts, whose computers nobody can open */
    public static function people(User $viewer): Builder
    {
        return User::query()->when(! $viewer->is_manager, fn (Builder $query) => $query->where(fn (Builder $query) => $query
            ->whereKey($viewer->id)->orWhereIn('id', DB::table('looks_after')->select('person_id')->where('carer_id', $viewer->id))));
    }

    /** @return Builder<Computer> */
    public static function computers(User $viewer): Builder
    {
        return Computer::whereIn('user_id', self::people($viewer)->select('id'));
    }

    /** Looking after someone is not enough to stop their computers from reporting. */
    public static function mayDisconnect(User $viewer, Computer $computer): bool
    {
        return $viewer->is_manager || $computer->user_id === $viewer->id;
    }
}
