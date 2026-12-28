<?php

namespace App\Http\Controllers;

use App\Models\Computer;
use App\Models\Run;
use App\People\Reach;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the computers did that the signed-in person may see, newest first. */
final class ActivityController
{
    private const int AT_ONCE = 50;

    public function __invoke(Request $request): JsonResponse
    {
        $ask = $request->validate([
            'computer' => ['uuid'],
            'result' => ['in:good,not_good'],
            'before' => ['integer', 'min:1'],
        ]);
        $computers = Reach::computers($request->user())->with('user')
            ->when($ask['computer'] ?? null, fn ($query, string $id) => $query->whereKey(strtolower($id)))->get()->keyBy('id');
        abort_if(isset($ask['computer']) && $computers->isEmpty(), 404);

        Run::listOlder($computers->keys());
        $runs = Run::whereIn('computer_id', $computers->keys())->orderByDesc('listed_at')->orderByDesc('id');
        if (isset($ask['result'])) {
            // Everything is one or the other, also a word from a newer computer.
            $runs->where('status', $ask['result'] === 'good' ? '=' : '!=', 'success');
        }
        if (isset($ask['before'])) {
            $last = Run::whereIn('computer_id', $computers->keys())->findOrFail((int) $ask['before']);
            $runs->where(fn ($query) => $query->where('listed_at', '<', $last->listed_at)
                ->orWhere(fn ($query) => $query->where('listed_at', $last->listed_at)->where('id', '<', $last->id)));
        }

        // One more, to know whether there are older ones.
        $runs = $runs->limit(self::AT_ONCE + 1)->get();
        $page = $runs->take(self::AT_ONCE);
        $names = $computers->map(fn (Computer $computer): array => $computer->names());

        return response()->json([
            'data' => $page->map(fn (Run $run): array => [
                'id' => $run->id,
                'computer' => ['id' => $run->computer_id, 'name' => $computers[$run->computer_id]->name,
                    'owner' => $computers[$run->computer_id]->ownerFor($request->user())],
                'kind' => $run->kind,
                // What it is called now, as on the other pages.
                'set' => $names[$run->computer_id][$run->set_id] ?? $run->set_name,
                'destination' => $names[$run->computer_id]["$run->set_id $run->destination_id"] ?? $run->destination_name,
                'status' => $run->status,
                'problem' => $run->problem,
                'startedAt' => $run->started_at->toIso8601ZuluString(),
                'bytesAdded' => $run->bytes_added,
            ])->all(),
            'next' => $runs->count() > self::AT_ONCE ? $page->last()->id : null,
        ]);
    }
}
