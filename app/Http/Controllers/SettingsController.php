<?php

namespace App\Http\Controllers;

use App\Computers\Settings;
use App\Models\Change;
use App\Models\Computer;
use App\Models\User;
use App\People\Reach;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** Asks a computer to change a backup set. Everyone who may see the computer can ask. The computer has the last word. */
final class SettingsController
{
    private const int MOST_FOLDERS = 100;

    public function store(Request $request, string $id, string $set): Response
    {
        $seen = Reach::computers($request->user())->findOrFail($id);
        $request->validate(['folders' => ['array', 'list', 'max:'.self::MOST_FOLDERS]]);
        $input = $request->validate([
            'basedOn' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'name' => ['string', 'max:200', 'not_regex:/\p{C}/u'],
            'folders' => ['array', 'min:1'],
            'folders.*' => ['required', 'string', 'max:1000', 'distinct:strict', function (string $name, mixed $value, Closure $fail): void {
                if (! is_string($value) || $value[0] !== '/' || preg_match('/\p{Cc}/u', $value) !== 0 || array_intersect(explode('/', $value), ['.', '..']) !== []) {
                    $fail('A folder has to be a whole path that begins with a slash.');
                }
            }],
            'schedule' => ['array:kind,minutes,minute,hour,weekday', 'required_array_keys:kind'],
            'schedule.kind' => ['string', Rule::in(['everyMinutes', 'hourly', 'daily', 'weekly'])],
            'schedule.minutes' => ['required_if:schedule.kind,everyMinutes', 'integer:strict', 'between:5,10080'],
            'schedule.minute' => ['required_if:schedule.kind,hourly,daily,weekly', 'integer:strict', 'between:0,59'],
            'schedule.hour' => ['required_if:schedule.kind,daily,weekly', 'integer:strict', 'between:0,23'],
            'schedule.weekday' => ['required_if:schedule.kind,weekly', 'integer:strict', 'between:1,7'],
            'keep' => ['array:'.implode(',', Settings::KEEP), 'required_array_keys:'.implode(',', Settings::KEEP)],
            'keep.*' => ['nullable', 'integer:strict', 'between:1,10000'],
        ]);

        if (isset($input['schedule'])) {
            $input['schedule'] = Arr::only($input['schedule'], ['kind', ...match ($input['schedule']['kind']) {
                'everyMinutes' => ['minutes'], 'hourly' => ['minute'], 'daily' => ['hour', 'minute'], 'weekly' => ['weekday', 'hour', 'minute'],
            }]);
        }

        Reach::locked($request->user(), $seen, function (User $viewer, Computer $computer) use ($set, $input): void {
            $now = $this->known($viewer, $computer, $set);
            abort_if($now['settings']['version'] !== $input['basedOn'], 409, 'The settings have changed meanwhile.');
            $wanted = array_filter(Arr::only($input, Settings::CHANGEABLE), fn (mixed $value, string $what): bool => match ($what) {
                'name' => $value !== $now['name'],
                'schedule' => $value != array_filter($now['schedule'], fn (mixed $part): bool => $part !== null),
                // In another order they are the same folders.
                'folders' => array_diff($value, $now['settings'][$what]) !== [] || array_diff($now['settings'][$what], $value) !== [],
                default => $value != $now['settings'][$what],
            }, ARRAY_FILTER_USE_BOTH);
            abort_if($wanted === [], 422, 'Nothing would change.');
            abort_if(array_diff(array_keys($wanted), $now['settings']['changeable']) !== [], 409, 'This can only be changed on the computer.');
            Settings::ask($viewer, $computer, $set, $input['basedOn'], $wanted);
        });

        return response()->noContent();
    }

    /** Takes back what the computer hasn't answered yet. */
    public function destroy(Request $request, string $id, string $set, string $change): Response
    {
        $seen = Reach::computers($request->user())->findOrFail($id);
        Reach::locked($request->user(), $seen, function (User $viewer, Computer $computer) use ($set, $change): void {
            abort_unless(Reach::computers($viewer)->whereKey($computer->id)->exists(), 403);
            abort_unless(Settings::withdraw($computer, $set, (int) $change), 409, 'The computer has answered already, or someone asked for something else.');
            Change::note(Change::SETTINGS_WITHDRAWN, $viewer, $computer->user, computer: $computer->name);
        });

        return response()->noContent();
    }

    /** @return array<string, mixed> the set as the computer last reported it */
    private function known(User $viewer, Computer $computer, string $set): array
    {
        abort_unless(Reach::computers($viewer)->whereKey($computer->id)->exists(), 403);
        abort_unless($computer->disconnected_at === null && $computer->remote_changes === true, 409, 'This computer takes no changes from here.');
        $known = Arr::first($computer->sets ?? [], fn (array $one): bool => strcasecmp($one['id'], $set) === 0) ?? abort(404);
        abort_unless(isset($known['settings']), 409, 'The computer didn’t say what its settings are.');

        return $known;
    }
}
