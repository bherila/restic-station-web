<?php

namespace App\Http\Controllers\Computer;

use App\Computers\Overdue;
use App\Computers\Reconnected;
use App\Computers\Settings;
use App\Computers\Text;
use App\Http\Middleware\ComputerKey;
use App\Models\Change;
use App\Models\Computer;
use App\Models\Run;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * A computer says how its backups are doing. Sending the same check-in twice changes nothing.
 *
 * Only the fields below are kept, whatever else is sent. Categories are checked for shape and not
 * against a list, so a newer computer can report something this version has no word for yet.
 */
final class CheckInController
{
    /** Checking many thousands of entries would keep the server busy. */
    private const int MOST_BYTES = 1_000_000;

    public const string WORD = 'regex:/^[a-z][a-zA-Z_]{0,29}$/D';

    private const string RUN_ID = 'regex:/^[A-Za-z0-9_-]{1,100}$/D';

    public function __invoke(Request $request): Response
    {
        abort_if(strlen($request->getContent()) > self::MOST_BYTES, 413, 'This check-in is too large.');
        // Counted before the rules for each entry run, which take long for thousands of them.
        $request->validate(['sets' => ['nullable', 'array', 'list', 'max:200'], 'runs' => ['array', 'list', 'max:200']]);
        $request->validate(['sets.*.destinations' => ['array', 'list', 'max:50'], 'sets.*.settings.folders' => ['array', 'list', 'max:100']]);

        $word = ['required', 'string', self::WORD];
        $time = ['date_format:Y-m-d\TH:i:s\Z'];
        $text = ['present', 'nullable', 'string'];
        $count = ['nullable', 'integer', 'min:0'];
        $report = $request->validate([
            'sentAt' => ['required', ...$time],
            'nextContactInSeconds' => ['present', 'nullable', 'integer', 'min:60', 'max:31536000'],
            'name' => $text,
            'platform' => $word,
            'version' => $text,

            'needsAttention' => ['required', 'boolean:strict'],
            'sets' => ['present', 'nullable', 'array'],
            'sets.*.id' => ['required', 'uuid'],
            'sets.*.name' => $text,
            'sets.*.schedule' => ['required', 'array'],
            'sets.*.schedule.kind' => $word,
            'sets.*.schedule.minutes' => $count,
            'sets.*.schedule.minute' => $count,
            'sets.*.schedule.hour' => $count,
            'sets.*.schedule.weekday' => $count,
            'sets.*.needsAttention' => ['required', 'boolean:strict'],
            'sets.*.running' => ['required', 'boolean:strict'],
            'sets.*.firstBackupOverdue' => ['boolean:strict'],
            'sets.*.nextDue' => ['nullable', ...$time],
            'sets.*.settings' => ['array', 'required_array_keys:version,folders,keep,changeable'],
            'sets.*.settings.version' => ['string', 'regex:/^[a-f0-9]{64}$/D'],
            'sets.*.settings.folders' => ['array', self::folders(...)],
            'sets.*.settings.keep' => ['array', 'required_array_keys:'.implode(',', Settings::KEEP)],
            ...array_fill_keys(array_map(fn (string $what): string => "sets.*.settings.keep.$what", Settings::KEEP), $count),
            'sets.*.settings.changeable' => ['array', 'list', 'max:20', self::words(...)],
            'sets.*.destinations' => ['present', 'array'],
            'sets.*.destinations.*.id' => ['required', 'uuid'],
            'sets.*.destinations.*.label' => $text,
            'sets.*.destinations.*.primary' => ['required', 'boolean:strict'],
            'sets.*.destinations.*.reachable' => ['nullable', 'boolean:strict'],

            'remoteChanges' => ['boolean:strict'],
            'partialConfiguration' => ['boolean:strict'],
            'moreRuns' => ['boolean:strict'],
            'runs' => ['present', 'array'],
            'runs.*.id' => ['required', 'string', self::RUN_ID],
            'runs.*.groupId' => ['required', 'string', self::RUN_ID],
            'runs.*.kind' => $word,
            'runs.*.setId' => ['required', 'uuid'],
            'runs.*.destinationId' => ['required', 'uuid'],
            'runs.*.status' => $word,
            'runs.*.trigger' => $word,
            'runs.*.startedAt' => ['required', ...$time],
            'runs.*.endedAt' => ['nullable', ...$time],
            'runs.*.filesNew' => $count,
            'runs.*.filesChanged' => $count,
            'runs.*.bytesAdded' => $count,
            'runs.*.problem' => ['nullable', 'string', self::WORD],
        ]);

        $wait = $report['nextContactInSeconds'];
        $sets = $report['sets'] === null ? null : array_map(self::named(...), $report['sets']);

        DB::transaction(function () use ($request, $report, $wait, $sets): void {
            // Locked first, so that two check-ins wait for each other, and nothing is stored for a
            // computer that was disconnected since this request began.
            $computer = Computer::whereKey($request->attributes->get('computer')->id)->lockForUpdate()->first();
            abort_if($computer?->key_hash === null, ComputerKey::notConnected());

            $continuous = $computer->last_seen_at !== null && $computer->next_contact_by?->gte(now()->startOfSecond());
            $computer->fill([
                'name' => Text::name($report['name']),
                'platform' => $report['platform'],
                'version' => Text::name($report['version'], 50),
                'last_seen_at' => now(),
                // Counted on our clock. The computer's may be wrong.
                'next_contact_by' => $wait === null ? null : now()->addSeconds($wait),
                'clock_ahead_seconds' => CarbonImmutable::parse($report['sentAt'])->getTimestamp() - now()->getTimestamp(),
                'needs_attention' => $report['needsAttention'] || $sets === null,
                'partial_configuration' => $sets === null || ($report['partialConfiguration'] ?? (
                    count($sets) === 200 || array_any($sets, fn (array $set): bool => in_array(count($set['destinations']), [10, 50], true))
                )),
                'more_runs' => $report['moreRuns'] ?? false,
                'remote_changes' => $report['remoteChanges'] ?? null,
                // Unknown now: the names stay, and nothing claims to be running.
                'sets' => $sets ?? array_map(fn (array $set): array => [...$set, 'running' => false], $computer->sets ?? []),
            ]);
            if (! $computer->remote_changes && Settings::turnedOff($computer)) {
                Change::note(Change::SETTINGS_REFUSED, null, $computer->user, computer: $computer->name);
            }
            $names = $computer->names();
            $runs = array_map(fn (array $run): array => $this->row($computer, $names, $run), $report['runs']);
            Reconnected::goOn($computer, $runs);
            Run::upsert(
                $runs,
                ['computer_id', 'run_id'],
                // Not where it is listed, nor the names it had.
                ['group_id', 'kind', 'set_id', 'destination_id', 'status', 'trigger', 'started_at', 'ended_at', 'files_new',
                    'files_changed', 'bytes_added', 'problem', 'updated_at'],
            );
            $computer->work = Overdue::observe($computer, $continuous);
            $computer->save();
        }, attempts: 3);

        return response()->noContent();
    }

    private static function folders(string $name, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || ! array_all($value, fn (mixed $folder): bool => is_string($folder) && $folder !== '' && mb_strlen($folder) <= 1000)) {
            $fail('Folders have to be text of at most 1000 characters.');
        }
    }

    private static function words(string $name, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || ! array_all($value, fn (mixed $word): bool => is_string($word) && preg_match('/^[a-z][a-zA-Z_]{0,29}$/D', $word) === 1)) {
            $fail('These have to be words.');
        }
    }

    /**
     * @param  array<string, mixed>  $set
     * @return array<string, mixed>
     */
    private static function named(array $set): array
    {
        return [...$set, 'name' => Text::name($set['name']), 'destinations' => array_map(
            fn (array $destination): array => [...$destination, 'label' => Text::name($destination['label'])],
            $set['destinations'],
        )];
    }

    /** Years before 1970 come from a wrong clock, and not every database can store them. */
    private static function time(string $time): string
    {
        return CarbonImmutable::parse($time)->max('1970-01-01T00:00:00Z')->toDateTimeString();
    }

    /**
     * @param  array<string, string>  $names
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function row(Computer $computer, array $names, array $run): array
    {
        $setId = strtolower($run['setId']);
        $destinationId = strtolower($run['destinationId']);
        $startedAt = self::time($run['startedAt']);

        return [
            'computer_id' => $computer->id,
            'run_id' => $run['id'],
            'group_id' => $run['groupId'],
            'kind' => $run['kind'],
            'set_id' => $setId,
            'destination_id' => $destinationId,
            'set_name' => $names[$setId] ?? null,
            'destination_name' => $names["$setId $destinationId"] ?? null,
            'status' => $run['status'],
            'trigger' => $run['trigger'],
            'started_at' => $startedAt,
            'listed_at' => min($startedAt, now()->toDateTimeString()),
            'ended_at' => isset($run['endedAt']) ? self::time($run['endedAt']) : null,
            'files_new' => $run['filesNew'] ?? null,
            'files_changed' => $run['filesChanged'] ?? null,
            'bytes_added' => $run['bytesAdded'] ?? null,
            'problem' => $run['problem'] ?? null,
        ];
    }
}
