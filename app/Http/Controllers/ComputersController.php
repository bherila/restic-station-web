<?php

namespace App\Http\Controllers;

use App\Models\Computer;
use App\Models\Run;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The signed-in person's own computers. Everything starts from their id, never from the address alone. */
final class ComputersController
{
    public function index(Request $request): JsonResponse
    {
        $computers = Computer::whereBelongsTo($request->user())->orderBy('name')->orderBy('id')->get();
        $last = $this->lastBackups($computers);

        return response()->json(['data' => $computers->map(fn (Computer $computer): array => [
            'id' => $computer->id,
            'name' => $computer->name,
            'platform' => $computer->platform,
            'version' => $computer->version,
            'state' => $computer->state(),
            'connectedAt' => $computer->created_at->toIso8601ZuluString(),
            'lastSeenAt' => $computer->last_seen_at?->toIso8601ZuluString(),
            'sets' => array_map(fn (array $set): array => [
                'id' => $set['id'],
                'name' => $set['name'],
                'needsAttention' => $set['needsAttention'],
                'running' => $set['running'],
                'lastBackup' => $last[$computer->id.' '.strtolower($set['id'])] ?? null,
            ], $computer->sets ?? []),
        ])->all()]);
    }

    public function destroy(Request $request, string $id): Response
    {
        Computer::whereBelongsTo($request->user())->findOrFail($id)->disconnect();

        return response()->noContent();
    }

    /**
     * @param  Collection<int, Computer>  $computers
     * @return array<string, array<string, mixed>> by computer id and set id
     */
    private function lastBackups(Collection $computers): array
    {
        $newest = Run::selectRaw('computer_id, set_id, max(started_at) as newest')
            ->whereIn('computer_id', $computers->modelKeys())->where('kind', 'backup')
            ->groupBy('computer_id', 'set_id');

        return Run::select('runs.*')->where('kind', 'backup')
            ->joinSub($newest, 'newest', fn ($join) => $join->on('runs.computer_id', 'newest.computer_id')
                ->on('runs.set_id', 'newest.set_id')->on('runs.started_at', 'newest.newest'))
            ->orderBy('runs.id')->get()
            ->mapWithKeys(fn (Run $run): array => [$run->computer_id.' '.$run->set_id => [
                'status' => $run->status,
                'startedAt' => $run->started_at->toIso8601ZuluString(),
                'problem' => $run->problem,
            ]])->all();
    }
}
