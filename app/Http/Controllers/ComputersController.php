<?php

namespace App\Http\Controllers;

use App\Computers\Overdue;
use App\Models\Computer;
use App\Models\Run;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** The signed-in person's own computers. Everything starts from their id, never from the address alone. */
final class ComputersController
{
    public function index(Request $request): JsonResponse
    {
        $computers = Computer::whereBelongsTo($request->user())->with('user')->orderBy('name')->orderBy('id')->get();
        $last = $this->lastBackups($computers);

        return response()->json(['data' => $computers->map(function (Computer $computer) use ($last): array {
            $state = $computer->state();
            $overdue = new Overdue($state === 'connected' ? $computer->work ?? [] : []);

            return [
                'id' => $computer->id,
                'name' => $computer->name,
                'platform' => $computer->platform,
                'version' => $computer->version,
                'state' => $state,
                'silentAfterDays' => $computer->silent_after_days,
                'connectedAt' => $computer->created_at->toIso8601ZuluString(),
                'partialConfiguration' => (bool) $computer->partial_configuration,
                'moreRuns' => (bool) $computer->more_runs,
                'lastSeenAt' => $computer->last_seen_at?->toIso8601ZuluString(),
                'needsAttention' => (bool) $computer->needs_attention,
                'sets' => array_map(fn (array $set): array => [
                    'id' => $set['id'],
                    'name' => $set['name'],
                    'needsAttention' => $set['needsAttention'],
                    'running' => $set['running'],
                    'overdue' => $overdue->summary($set),
                    'lastBackup' => $last[$computer->id.' '.strtolower($set['id'])] ?? null,
                ], $computer->sets ?? []),
            ];
        })->all()]);
    }

    public function update(Request $request, string $id): Response
    {
        $computer = Computer::whereBelongsTo($request->user())->findOrFail($id);
        $computer->update(['silent_after_days' => $request->validate([
            'silentAfterDays' => ['present', 'nullable', 'integer:strict', Rule::in(Computer::SILENT_AFTER_DAYS)],
        ])['silentAfterDays']]);

        return response()->noContent();
    }

    public function destroy(Request $request, string $id): Response
    {
        Computer::whereBelongsTo($request->user())->findOrFail($id)->disconnect();

        return response()->noContent();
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
            ->mapWithKeys(fn (Run $run): array => [$run->computer_id.' '.$run->set_id => [
                'status' => $run->status,
                'startedAt' => $run->started_at->toIso8601ZuluString(),
                'problem' => $run->problem,
            ]])->all();
    }
}
