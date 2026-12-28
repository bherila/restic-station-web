<?php

namespace App\Computers;

use App\Models\Change;
use App\Models\Computer;
use App\Models\SettingsChange;
use App\Models\User;
use App\People\Reach;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Settings of a computer's backup sets that someone wants changed. They are kept here until the computer
 * fetches them. It checks them by its own rules, applies or refuses them, and says which.
 *
 * Call everything that changes something with the computer locked.
 */
final class Settings
{
    /** What can be changed from here, and nothing else ever: no address, no command, no exclusion, nothing that deletes. */
    public const array CHANGEABLE = ['name', 'folders', 'schedule', 'keep'];

    /** How many backups to keep of each kind. With none of them, every backup is kept. */
    public const array KEEP = ['last', 'hourly', 'daily', 'weekly', 'monthly', 'yearly'];

    /**
     * The last change of each set that still counts. One whose asker may no longer see the computer is
     * gone, also when their role ended only after they asked.
     *
     * @return Collection<string, SettingsChange> by set id
     */
    public static function current(Computer $computer): Collection
    {
        $last = SettingsChange::selectRaw('max(id)')->whereBelongsTo($computer)->where('status', '!=', SettingsChange::WITHDRAWN)->groupBy('set_id');
        $changes = SettingsChange::with('asker')->whereIn('id', $last)->orderBy('id')->get();
        $trusted = $changes->filter(fn (SettingsChange $change): bool => $change->isOpen())->pluck('asker')->filter()->unique('id')
            ->filter(fn (User $asker): bool => ! $asker->trashed() && Reach::computers($asker)->whereKey($computer->id)->exists())->pluck('id')->all();

        return $changes->filter(fn (SettingsChange $change): bool => ! $change->isOpen() || in_array($change->asked_by, $trusted, true))->keyBy('set_id');
    }

    /** @param  array<string, mixed>  $wanted */
    public static function ask(User $by, Computer $computer, string $set, string $basedOn, array $wanted): void
    {
        self::withdraw($computer, $set);
        SettingsChange::create(['computer_id' => $computer->id, 'set_id' => strtolower($set), 'asked_by' => $by->id, 'asked_at' => now(),
            'based_on' => $basedOn, 'wanted' => $wanted, 'status' => SettingsChange::OPEN]);
        Change::note(Change::SETTINGS_ASKED, $by, $computer->user, computer: $computer->name);
    }

    /**
     * @param  ?int  $id  null for whichever there is
     * @return bool whether there was one that the computer had not answered
     */
    public static function withdraw(Computer $computer, string $set, ?int $id = null): bool
    {
        return SettingsChange::whereBelongsTo($computer)->where('set_id', strtolower($set))->when($id !== null, fn ($query) => $query->whereKey($id))
            ->whereIn('status', SettingsChange::UNANSWERED)->update(['status' => SettingsChange::WITHDRAWN]) > 0;
    }

    /**
     * Ends what someone asked of computers that they may not see any more. For good: a role that is given
     * back later must not bring it back. Call it whenever a role or an account ended, with the person locked.
     */
    public static function roleEnded(User $asker): void
    {
        $asked = fn (): Builder => SettingsChange::where('asked_by', $asker->id)->whereIn('status', SettingsChange::UNANSWERED);
        $computers = $asked()->distinct()->pluck('computer_id');
        $gone = $computers->diff(Reach::computers($asker)->whereKey($computers)->pluck('id'));
        // The computers before what is asked of them, as when they check in.
        Computer::whereKey($gone)->orderBy('id')->lockForUpdate()->pluck('id');
        $asked()->whereIn('computer_id', $gone)->update(['status' => SettingsChange::WITHDRAWN]);
    }

    /**
     * The computer takes no changes any more, or was disconnected. Nobody there would answer the open ones,
     * and the names of its folders were only known here because of them. Save the computer afterwards.
     *
     * @return bool whether one was open
     */
    public static function turnedOff(Computer $computer): bool
    {
        $computer->sets = $computer->sets === null ? null : array_map(fn (array $set): array => Arr::except($set, 'settings'), $computer->sets);
        $ended = false;
        SettingsChange::whereBelongsTo($computer)->where(fn (Builder $query) => $query->whereIn('status', SettingsChange::UNANSWERED)->orWhereJsonContainsKey('wanted->folders'))
            ->lockForUpdate()->get()->each(function (SettingsChange $change) use (&$ended): void {
                $change->wanted = Arr::except($change->wanted, 'folders');
                if ($change->isOpen()) {
                    $change->fill(['status' => SettingsChange::REFUSED, 'reason' => 'turned_off', 'answered_at' => now()]);
                    $ended = true;
                }
                $change->save();
            });

        return $ended;
    }

    /** What the computer did. It may say so more than once, or about one that was taken back after it had fetched it. */
    public static function answer(Computer $computer, SettingsChange $change, string $status, ?string $reason): void
    {
        $news = match ($status) {
            SettingsChange::WAITING => $change->status === SettingsChange::OPEN,
            SettingsChange::REFUSED => $change->isOpen(),
            // It happened, whatever became of the wish meanwhile.
            default => $change->status !== SettingsChange::APPLIED,
        };
        if (! $news) {
            return;
        }
        $change->update(['status' => $status, 'reason' => $status === SettingsChange::REFUSED ? $reason ?? 'other' : null, 'answered_at' => now()]);
        if ($status !== SettingsChange::WAITING) {
            Change::note($status === SettingsChange::APPLIED ? Change::SETTINGS_APPLIED : Change::SETTINGS_REFUSED, null, $computer->user, computer: $computer->name);
        }
    }
}
