<?php

namespace App\Http\Controllers\Computer;

use App\Models\Computer;
use App\Models\Run;
use Carbon\CarbonImmutable;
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

    private const string WORD = 'regex:/^[a-z][a-zA-Z_]{0,29}$/D';

    private const string RUN_ID = 'regex:/^[A-Za-z0-9_-]{1,100}$/D';

    public function __invoke(Request $request): Response
    {
        abort_if(strlen($request->getContent()) > self::MOST_BYTES, 413, 'This check-in is too large.');
        $word = ['required', 'string', self::WORD];
        $time = ['date_format:Y-m-d\TH:i:s\Z', 'after:1970-01-01', 'before:9999-01-01'];
        $count = ['nullable', 'integer', 'min:0'];
        $report = $request->validate([
            'sentAt' => ['required', ...$time],
            'nextContactInSeconds' => ['present', 'nullable', 'integer', 'min:60', 'max:31536000'],
            'name' => ['required', 'string', 'max:200'],
            'platform' => $word,
            'version' => ['required', 'string', 'max:50'],

            'sets' => ['present', 'array', 'list', 'max:200'],
            'sets.*.id' => ['required', 'uuid'],
            'sets.*.name' => ['required', 'string', 'max:200'],
            'sets.*.schedule' => ['required', 'array'],
            'sets.*.schedule.kind' => $word,
            'sets.*.schedule.minutes' => $count,
            'sets.*.schedule.minute' => $count,
            'sets.*.schedule.hour' => $count,
            'sets.*.schedule.weekday' => $count,
            'sets.*.needsAttention' => ['required', 'boolean:strict'],
            'sets.*.running' => ['required', 'boolean:strict'],
            'sets.*.nextDue' => ['nullable', ...$time],
            'sets.*.destinations' => ['present', 'array', 'list', 'max:50'],
            'sets.*.destinations.*.id' => ['required', 'uuid'],
            'sets.*.destinations.*.label' => ['required', 'string', 'max:200'],
            'sets.*.destinations.*.primary' => ['required', 'boolean:strict'],
            'sets.*.destinations.*.reachable' => ['nullable', 'boolean:strict'],

            'runs' => ['present', 'array', 'list', 'max:200'],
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

        /** @var Computer $computer */
        $computer = $request->attributes->get('computer');
        $wait = $report['nextContactInSeconds'];

        DB::transaction(function () use ($computer, $report, $wait): void {
            Run::upsert(
                array_map(fn (array $run): array => $this->row($computer, $run), $report['runs']),
                ['computer_id', 'run_id'],
                ['kind', 'status', 'started_at', 'ended_at', 'files_new', 'files_changed', 'bytes_added', 'problem', 'updated_at'],
            );
            // Only while still connected: it may have been disconnected since this request began.
            Computer::whereKey($computer->id)->whereNull('disconnected_at')->update([
                'name' => $report['name'],
                'platform' => $report['platform'],
                'version' => $report['version'],
                'last_seen_at' => now(),
                // Counted on our clock. The computer's may be wrong.
                'next_contact_by' => $wait === null ? null : now()->addSeconds($wait),
                'clock_ahead_seconds' => CarbonImmutable::parse($report['sentAt'])->getTimestamp() - now()->getTimestamp(),
                'sets' => json_encode($report['sets'], JSON_THROW_ON_ERROR),
            ]);
        });

        return response()->noContent();
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function row(Computer $computer, array $run): array
    {
        return [
            'computer_id' => $computer->id,
            'run_id' => $run['id'],
            'group_id' => $run['groupId'],
            'kind' => $run['kind'],
            'set_id' => strtolower($run['setId']),
            'destination_id' => strtolower($run['destinationId']),
            'status' => $run['status'],
            'trigger' => $run['trigger'],
            'started_at' => CarbonImmutable::parse($run['startedAt'])->toDateTimeString(),
            'ended_at' => isset($run['endedAt']) ? CarbonImmutable::parse($run['endedAt'])->toDateTimeString() : null,
            'files_new' => $run['filesNew'] ?? null,
            'files_changed' => $run['filesChanged'] ?? null,
            'bytes_added' => $run['bytesAdded'] ?? null,
            'problem' => $run['problem'] ?? null,
        ];
    }
}
