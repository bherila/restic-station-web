<?php

namespace App\Http\Controllers;

use App\Computers\Days;
use App\Computers\Details;
use App\Computers\Failing;
use App\Computers\Overdue;
use App\Models\Change;
use App\Models\Computer;
use App\Models\Run;
use App\Models\User;
use App\People\Reach;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The computers that the signed-in person may see. Everything starts from who they are, never from the address alone. */
final class ComputersController
{
    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $computers = Reach::computers($viewer)->with('user')->orderBy('name')->orderBy('id')->get();
        $last = $this->lastBackups($computers);
        $failing = new Failing($computers);
        $days = $request->has('dayStarts') ? new Days($computers, $this->dayStarts($request)) : null;

        return response()->json(['data' => $computers->map(fn (Computer $computer): array => $this->describe($viewer, $computer, $last, $failing, $days))->all()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $computer = Reach::computers($request->user())->findOrFail($id);
        $only = new Collection([$computer]);
        $days = new Days($only, $this->dayStarts($request));

        return response()->json(['data' => [
            'computer' => $this->describe($request->user(), $computer, $this->lastBackups($only), new Failing($only)),
            'sets' => Details::sets($computer, $days),
        ]]);
    }

    /** When its owner gets an email. So nobody else can change it, whatever they may see. */
    public function update(Request $request, string $id): Response
    {
        $computer = Computer::whereBelongsTo($request->user())->findOrFail($id);
        $computer->update(['silent_after_days' => $request->validate([
            'silentAfterDays' => ['present', 'nullable', 'integer:strict', Rule::in(Computer::SILENT_AFTER_DAYS)],
        ])['silentAfterDays']]);

        return response()->noContent();
    }

    /** Forgets a computer and its history. Its backups stay where they are. */
    public function remove(Request $request, string $id): Response
    {
        $viewer = $request->user();
        $seen = Reach::computers($viewer)->find($id) ?? ($viewer->is_manager ? Reach::leftBehind()->findOrFail($id) : abort(404));
        $this->locked($viewer, $seen, function (User $viewer, Computer $computer): void {
            abort_unless($viewer->is_manager, 403);
            abort_unless(Reach::mayRemove($viewer, $computer), 409, 'Disconnect it first.');
            Change::note(Change::REMOVED, $viewer, $computer->user, computer: $computer->name);
            $computer->delete();
        });

        return response()->noContent();
    }

    public function destroy(Request $request, string $id): Response
    {
        $seen = Reach::computers($request->user())->findOrFail($id);
        $this->locked($request->user(), $seen, function (User $viewer, Computer $computer): void {
            abort_unless(Reach::mayDisconnect($viewer, $computer), 403);
            if ($computer->disconnect()) {
                Change::note(Change::DISCONNECTED, $viewer, $computer->user, computer: $computer->name);
            }
        });

        return response()->noContent();
    }

    /**
     * With what is known about both now, because someone's role may just have ended. People are locked
     * before computers, as in CloseAccount.
     *
     * @param  Closure(User, Computer): void  $do
     */
    private function locked(User $viewer, Computer $computer, Closure $do): void
    {
        DB::transaction(function () use ($viewer, $computer, $do): void {
            $viewer = User::whereKey([$viewer->id, $computer->user_id])->orderBy('id')->lockForUpdate()->get()->find($viewer->id);
            abort_if($viewer === null, 403);
            $do($viewer, Computer::lockForUpdate()->findOrFail($computer->id));
        }, attempts: 3);
    }

    /** @return non-empty-list<int> */
    private function dayStarts(Request $request): array
    {
        $input = $request->validate(['dayStarts' => ['bail', 'required', 'string', 'regex:/^\d{1,10}(,\d{1,10}){13}$/D', function (string $name, string $value, Closure $fail): void {
            $starts = array_map(intval(...), explode(',', $value));
            for ($day = 1; $day < count($starts); $day++) {
                if ($starts[$day] <= $starts[$day - 1]) {
                    $fail('Each day has to begin after the one before.');

                    return;
                }
            }
        }]]);

        return array_map(intval(...), explode(',', $input['dayStarts']));
    }

    /**
     * @param  array<string, array<string, mixed>>  $last
     * @return array<string, mixed>
     */
    private function describe(User $viewer, Computer $computer, array $last, Failing $failing, ?Days $days = null): array
    {
        $state = $computer->state();
        $overdue = new Overdue($state === 'connected' ? $computer->work ?? [] : []);

        return [
            'id' => $computer->id,
            'name' => $computer->name,
            'owner' => $computer->ownerFor($viewer),
            'mayDisconnect' => Reach::mayDisconnect($viewer, $computer),
            'mayRemove' => Reach::mayRemove($viewer, $computer),
            'platform' => $computer->platform,
            'version' => $computer->version,
            'state' => $state,
            'silentAfterDays' => $computer->silent_after_days,
            'connectedAt' => $computer->created_at->toIso8601ZuluString(),
            'partialConfiguration' => (bool) $computer->partial_configuration,
            'moreRuns' => (bool) $computer->more_runs,
            'overdueKnown' => Overdue::canJudge($computer),
            'lastSeenAt' => $computer->last_seen_at?->toIso8601ZuluString(),
            'needsAttention' => (bool) $computer->needs_attention,
            'sets' => array_map(fn (array $set): array => [
                'id' => $set['id'],
                'name' => $set['name'],
                'needsAttention' => $set['needsAttention'],
                'running' => $set['running'],
                'overdue' => $overdue->summary($set),
                'failing' => $failing->of($computer, $set),
                'lastBackup' => $last[$computer->id.' '.strtolower($set['id'])] ?? null,
                ...($days === null ? [] : ['days' => $days->of($computer, $set['id'])]),
            ], $computer->sets ?? []),
        ];
    }

    /**
     * The last one that arrived. A computer sends them in the order they ended, so a clock that was
     * once years ahead can't hide every failure after it.
     *
     * @param  Collection<int, Computer>  $computers
     * @return array<string, array<string, mixed>> by computer id and set id
     */
    private function lastBackups(Collection $computers): array
    {
        $last = Run::selectRaw('max(id)')->whereIn('computer_id', $computers->modelKeys())->where('kind', 'backup')
            ->groupBy('computer_id', 'set_id');

        return Run::whereIn('id', $last)->get()
            ->mapWithKeys(fn (Run $run): array => [$run->computer_id.' '.$run->set_id => $run->summary()])->all();
    }
}
