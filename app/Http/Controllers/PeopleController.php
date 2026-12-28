<?php

namespace App\Http\Controllers;

use App\Models\Change;
use App\Models\Computer;
use App\Models\Invitation;
use App\Models\User;
use App\People\Invitations;
use App\People\Reach;
use App\People\RoleRefused;
use App\People\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Who can see whose computers. Everyone sees that about themselves, and managers see and change it for everyone. */
final readonly class PeopleController
{
    private const int CHANGES_AT_ONCE = 50;

    public function __construct(private Roles $roles) {}

    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $carers = DB::table('looks_after')->where('person_id', $viewer->id)->pluck('carer_id');
        $seenBy = User::whereKeyNot($viewer->id)->where(fn ($query) => $query->where('is_manager', true)->orWhereIn('id', $carers))
            ->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => [
            'seenBy' => $seenBy->map(fn (User $person): array => [...self::name($person), 'manager' => $person->is_manager,
                'looksAfterYou' => $carers->contains($person->id)])->all(),
            'looksAfter' => User::whereIn('id', $this->roles->looksAfter($viewer))->orderBy('name')->orderBy('id')->get()->map(self::name(...))->all(),
            'everyone' => $viewer->is_manager ? $this->everyone() : null,
            // Null when nobody can invite from here, or this person may not.
            'invitations' => $viewer->is_manager && Invitations::available() ? Invitation::with('inviter')->orderBy('email')->get()->map(fn (Invitation $invitation): array => [
                'id' => $invitation->id, 'email' => $invitation->email, 'expiresAt' => $invitation->invitation_id === null ? null : $invitation->expires_at->toIso8601ZuluString(),
                'invitedBy' => $invitation->inviter?->name,
            ])->all() : null,
            'leftBehind' => $viewer->is_manager ? Reach::leftBehind()->orderBy('name')->orderBy('id')->get()->map(fn (Computer $computer): array => [
                'id' => $computer->id, 'name' => $computer->name, 'lastSeenAt' => $computer->last_seen_at?->toIso8601ZuluString(),
            ])->all() : [],
        ]]);
    }

    public function update(Request $request, string $id): Response
    {
        $rules = [];
        // Apart, because the same person in both is no repetition.
        foreach (['now', 'before'] as $role) {
            $rules += [$role => ['required', 'array:manager,looksAfter'], "$role.manager" => ['required', 'boolean:strict'],
                "$role.looksAfter" => ['present', 'list', 'max:1000'], "$role.looksAfter.*" => ['integer:strict', 'min:1', 'distinct']];
        }
        $input = $request->validate($rules);
        try {
            $this->roles->change($request->user(), (int) $id, $input['now']['manager'], $input['now']['looksAfter'], $input['before']);
        } catch (RoleRefused $refused) {
            abort($refused->status, $refused->getMessage());
        }

        return response()->noContent();
    }

    public function stop(Request $request, string $id): Response
    {
        abort_unless($this->roles->stop($request->user(), (int) $id), 404);

        return response()->noContent();
    }

    /** What the reader made, or what was changed about someone whose computers they may see. */
    public function changes(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $before = $request->validate(['before' => ['integer', 'min:1']])['before'] ?? null;
        $changes = Change::with(['maker', 'person', 'carer'])
            ->when(! $viewer->is_manager, fn ($query) => $query->where(fn ($query) => $query
                ->where('made_by', $viewer->id)->orWhere('carer_id', $viewer->id)->orWhereIn('person_id', Reach::people($viewer)->select('id'))))
            ->when($before, fn ($query) => $query->where('id', '<', (int) $before))
            ->orderByDesc('id')->limit(self::CHANGES_AT_ONCE + 1)->get();
        $page = $changes->take(self::CHANGES_AT_ONCE);
        $who = fn (?User $person): ?array => $person === null ? null : [...self::name($person), 'you' => $person->is($viewer)];

        return response()->json([
            'data' => $page->map(fn (Change $change): array => [
                'id' => $change->id,
                'what' => $change->what,
                'madeAt' => $change->made_at->toIso8601ZuluString(),
                'madeBy' => $who($change->maker),
                'person' => $who($change->person),
                'carer' => $who($change->carer),
                'computer' => $change->computer,
            ])->all(),
            'next' => $changes->count() > self::CHANGES_AT_ONCE ? $page->last()->id : null,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function everyone(): array
    {
        $people = User::orderBy('name')->orderBy('id')->get();
        $looksAfter = DB::table('looks_after')->whereIn('person_id', $people->modelKeys())->orderBy('person_id')->get()->groupBy('carer_id');
        $computers = Computer::whereNull('disconnected_at')->selectRaw('user_id, count(*) as number')->groupBy('user_id')->pluck('number', 'user_id');

        return $people->map(fn (User $person): array => [
            ...self::name($person),
            'email' => $person->email,
            'manager' => $person->is_manager,
            'looksAfter' => $looksAfter->get($person->id, collect())->map(fn (object $row): int => (int) $row->person_id)->all(),
            'computers' => (int) $computers->get($person->id, 0),
        ])->all();
    }

    /** @return array{id: int, name: string} */
    private static function name(User $person): array
    {
        return ['id' => $person->id, 'name' => $person->name];
    }
}
