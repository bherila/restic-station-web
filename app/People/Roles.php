<?php

namespace App\People;

use App\Computers\Settings;
use App\Models\Change;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is a manager, and who looks after whom. Nothing else writes these, except CloseAccount.
 *
 * Every change locks all managers and everyone it is about. So two managers can't remove each other at
 * the same time and leave none, and someone who just stopped being a manager can't finish a change.
 */
final class Roles
{
    /**
     * @param  User|null  $by  null when it is done on the server
     * @param  list<int>|null  $looksAfter  null to leave it as it is
     * @param  array{manager: bool, looksAfter: list<int>}|null  $before  what the change was based on
     *
     * @throws RoleRefused
     */
    public function change(?User $by, int $id, bool $manager, ?array $looksAfter, ?array $before = null): void
    {
        DB::transaction(function () use ($by, $id, $manager, $looksAfter, $before): void {
            $people = $this->lock([$id, ...$looksAfter ?? [], ...($by === null ? [] : [$by->id])]);
            if ($by !== null && ! $people->find($by->id)?->is_manager) {
                throw new RoleRefused(403, 'Only a manager can do this.');
            }
            $person = $people->find($id) ?? throw new RoleRefused(404, 'This person isn’t here any more.');
            $now = $this->looksAfter($person);
            $looksAfter ??= $now;
            // Also when the same change arrives twice, because the first answer was lost.
            if ($person->is_manager === $manager && ! array_diff($looksAfter, $now) && ! array_diff($now, $looksAfter)) {
                return;
            }
            if ($before !== null && ($before['manager'] !== $person->is_manager || array_diff($before['looksAfter'], $now) || array_diff($now, $before['looksAfter']))) {
                throw new RoleRefused(409, 'Someone else changed this meanwhile.');
            }
            if (in_array($id, $looksAfter, true) || $people->only($new = array_diff($looksAfter, $now))->count() !== count($new)) {
                throw new RoleRefused(422, 'They can only look after someone else who is here.');
            }
            if ($person->is_manager && ! $manager && $people->where('is_manager', true)->count() === 1) {
                throw new RoleRefused(422, 'There has to be at least one manager.');
            }

            if ($person->is_manager !== $manager) {
                $person->forceFill(['is_manager' => $manager])->save();
                Change::note($manager ? Change::MANAGER : Change::NOT_MANAGER, $by, $person);
            }
            foreach ($new as $added) {
                DB::table('looks_after')->insert(['carer_id' => $id, 'person_id' => $added]);
                Change::note(Change::LOOKED_AFTER, $by, $people->find($added), $person);
            }
            foreach (array_diff($now, $looksAfter) as $old) {
                $this->end($by, $person, User::withTrashed()->findOrFail($old));
            }
            Settings::roleEnded($person);
        }, attempts: 3);
    }

    /** Someone no longer wants to be looked after. That needs no manager. */
    public function stop(User $person, int $carerId): bool
    {
        return DB::transaction(function () use ($person, $carerId): bool {
            $carer = $this->lock([$person->id, $carerId])->find($carerId);

            if ($carer === null || ! $this->end($person, $carer, $person)) {
                return false;
            }
            Settings::roleEnded($carer);

            return true;
        }, attempts: 3);
    }

    /** @return list<int> */
    public function looksAfter(User $carer): array
    {
        return DB::table('looks_after')->where('carer_id', $carer->id)->orderBy('person_id')->pluck('person_id')->map(intval(...))->all();
    }

    private function end(?User $by, User $carer, User $person): bool
    {
        $ended = DB::table('looks_after')->where('carer_id', $carer->id)->where('person_id', $person->id)->delete() > 0;
        if ($ended) {
            Change::note(Change::NOT_LOOKED_AFTER, $by, $person, $carer);
        }

        return $ended;
    }

    /**
     * In the same order every time, so that two changes don't wait for each other.
     *
     * @param  list<int>  $ids
     * @return Collection<int, User>
     */
    private function lock(array $ids): Collection
    {
        return User::where(fn ($query) => $query->where('is_manager', true)->orWhereIn('id', $ids))->orderBy('id')->lockForUpdate()->get();
    }
}
