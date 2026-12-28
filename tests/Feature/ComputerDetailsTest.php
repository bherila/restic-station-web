<?php

namespace Tests\Feature;

use App\Models\Computer;
use App\Models\Run;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ChecksDescription;
use Tests\TestCase;

/** The page of one computer. */
final class ComputerDetailsTest extends TestCase
{
    use ChecksDescription, RefreshDatabase;

    private const string KEY = 'rsc_ddddddddddddddddddddddddddddddddddddddddddd';

    private const string SET = '6F9619FF-8B86-D011-B42D-00C04FC964FF';

    private const string OFFICE = '6F9619FF-8B86-D011-B42D-00C04FC964F0';

    private const string CLOUD = '6F9619FF-8B86-D011-B42D-00C04FC964F1';

    private Computer $computer;

    private int $run = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-15T12:00:00Z');
        $this->computer = Computer::factory()->create(['key_hash' => hash('sha256', self::KEY)]);
    }

    public function test_the_owner_sees_schedule_days_and_destinations(): void
    {
        $this->report([
            ['startedAt' => '2026-03-13T01:00:00Z'],
            ['startedAt' => '2026-03-13T01:10:00Z', 'kind' => 'copy', 'destinationId' => self::CLOUD],
            ['startedAt' => '2026-03-14T01:00:00Z', 'status' => 'failed', 'problem' => 'storage_full'],
            ['startedAt' => '2026-03-14T01:10:00Z', 'kind' => 'copy', 'destinationId' => self::CLOUD, 'status' => 'skipped', 'problem' => 'destination_offline'],
            ['startedAt' => '2026-03-14T02:00:00Z', 'kind' => 'check'],
            ['startedAt' => '2026-03-14T03:00:00Z', 'kind' => 'prune'],
        ]);

        $answer = $this->details();
        $this->assertDescribed($answer, 'get', '/api/v1/computers/{id}');
        // The same as in the list of all computers.
        $this->assertSame($this->getJson('/api/v1/computers')->json('data.0'), $answer->json('data.computer'));
        $this->assertCount(1, $answer->json('data.sets'));
        $set = $answer->json('data.sets.0');
        $this->assertSame(['kind' => 'daily', 'minutes' => null, 'minute' => 0, 'hour' => 1, 'weekday' => null], $set['schedule']);
        $this->assertSame('2026-03-16T01:00:00Z', $set['nextDue']);
        $this->assertSame([...array_fill(0, 11, 'none'), 'good', 'not_good', 'none'], $set['days']);
        $this->assertSame([[
            'id' => self::OFFICE, 'label' => 'Office', 'primary' => true, 'reachable' => null,
            'last' => ['status' => 'failed', 'startedAt' => '2026-03-14T01:00:00Z', 'problem' => 'storage_full'],
            'lastGoodAt' => '2026-03-13T01:00:00Z',
            'lastCheck' => ['status' => 'success', 'startedAt' => '2026-03-14T02:00:00Z', 'problem' => null],
        ], [
            'id' => self::CLOUD, 'label' => 'Cloud', 'primary' => false, 'reachable' => false,
            'last' => ['status' => 'skipped', 'startedAt' => '2026-03-14T01:10:00Z', 'problem' => 'destination_offline'],
            'lastGoodAt' => '2026-03-13T01:10:00Z',
            'lastCheck' => null,
        ]], $set['destinations']);
    }

    public function test_only_the_owner_sees_it(): void
    {
        $this->report([[]]);
        $address = '/api/v1/computers/'.$this->computer->id;

        $this->assertDescribed($this->withoutToken()->getJson($address)->assertUnauthorized(), 'get', '/api/v1/computers/{id}');
        $this->actingAs(Computer::factory()->create()->user);
        $this->assertDescribed($this->getJson($address)->assertNotFound(), 'get', '/api/v1/computers/{id}');
        $this->getJson($address.'?dayStarts=x')->assertNotFound();
        $this->getJson('/api/v1/computers/x')->assertNotFound();
    }

    public function test_one_good_backup_makes_a_good_day_and_other_sets_dont(): void
    {
        $this->report([
            ['status' => 'failed'], [], ['status' => 'warning'],
            ['startedAt' => '2026-03-14T09:00:00Z', 'status' => 'sUccess'],
            ['startedAt' => '2026-03-13T09:00:00Z', 'setId' => self::CLOUD],
            ['startedAt' => '2026-03-12T09:00:00Z', 'kind' => 'copy'],
        ]);

        $this->assertSame(['none', 'none', 'not_good', 'good'], array_slice($this->days(), -4));
    }

    public function test_days_begin_where_the_person_is(): void
    {
        $this->report([['startedAt' => '2026-03-01T23:59:59Z'], ['startedAt' => '2026-03-02T00:00:00Z'], ['startedAt' => '2026-03-14T23:30:00Z']]);

        // From midnight 13 days ago, and not a second before.
        $this->assertSame([0, 12], array_keys($this->days(), 'good'));
        // In Auckland it's 01:00 on the 16th.
        $this->assertSame([12], array_keys($this->days('Pacific/Auckland'), 'good'));
        // Half an hour past the hour in India: the 14th ended at 18:30 UTC.
        $this->assertSame([0, 13], array_keys($this->days('Asia/Kolkata'), 'good'));
        // Los Angeles changed its clocks on the 8th: 00:30 there is 08:30 before and 07:30 after. Today is the 15th.
        Run::query()->delete();
        $this->report([['startedAt' => '2026-03-07T08:30:00Z'], ['startedAt' => '2026-03-10T07:30:00Z']]);
        $this->assertSame([5, 8], array_keys($this->days('America/Los_Angeles'), 'good'));
    }

    public function test_only_fourteen_days_in_order_are_accepted(): void
    {
        $this->report([[]]);
        $this->actingAs($this->computer->user);
        $right = $this->dayStarts('UTC');
        $wrong = [
            [], array_slice($right, 1), [...$right, 9999999999], array_reverse($right), [$right[0], ...array_slice($right, 0, 13)],
            [-1, ...array_slice($right, 1)], [...array_slice($right, 0, 13), 10000000000], ['x', ...array_slice($right, 1)], ['', ...array_slice($right, 1)],
        ];

        foreach ([...array_map(fn (array $starts): string => '?dayStarts='.implode(',', $starts), $wrong), '', '?dayStarts[]=1', '?dayStarts='.implode(',', $right).'%0A,'] as $query) {
            $answer = $this->getJson('/api/v1/computers/'.$this->computer->id.$query)->assertUnprocessable();
            $this->assertDescribed($answer, 'get', '/api/v1/computers/{id}');
        }
        // The largest that is accepted, and the smallest.
        $this->getJson('/api/v1/computers/'.$this->computer->id.'?dayStarts='.implode(',', [...range(0, 12), 9999999999]))->assertOk();
    }

    public function test_the_list_has_the_same_days_and_never_mixes_computers(): void
    {
        $this->report([['startedAt' => '2026-03-11T01:00:00Z', 'status' => 'failed'], ['startedAt' => '2026-03-14T01:00:00Z', 'status' => 'failed'], ['startedAt' => '2026-03-13T01:00:00Z']]);
        // The same set on other computers, as after copying a configuration: one that isn't heard any more, and somebody else's.
        $sets = $this->computer->refresh()->sets;
        $silent = Computer::factory()->for($this->computer->user)->create(['name' => 'zzz', 'sets' => $sets, 'last_seen_at' => '2026-03-12T12:00:00Z']);
        $foreign = Computer::factory()->create(['sets' => $sets, 'last_seen_at' => now()]);
        foreach ([[$silent, '2026-03-11 01:00:00'], [$foreign, '2026-03-10 01:00:00'], [$foreign, '2026-03-14 01:00:00']] as $number => [$computer, $time]) {
            Run::create([...$this->computer->runs()->firstOrFail()->makeHidden('id')->getAttributes(), 'id' => 1000 + $number, 'run_id' => "other-$number",
                'computer_id' => $computer->id, 'status' => 'success', 'started_at' => $time, 'listed_at' => $time]);
        }

        $answer = $this->list($this->dayStarts('UTC'))->assertJsonCount(2, 'data');
        $this->assertSame([...array_fill(0, 9, 'none'), 'not_good', 'none', 'good', 'not_good', 'none'], $answer->json('data.0.sets.0.days'));
        $this->assertSame([...array_fill(0, 9, 'none'), 'good', 'unknown', 'unknown', 'unknown', 'unknown'], $answer->json('data.1.sets.0.days'));
        $this->assertSame($this->days(), $answer->json('data.0.sets.0.days'));
        // In Auckland the 16th has begun.
        $this->assertSame([10], array_keys($this->list($this->dayStarts('Pacific/Auckland'))->json('data.0.sets.0.days'), 'good'));
    }

    public function test_a_good_backup_does_not_hide_a_failed_copy_or_a_damaged_repository(): void
    {
        $copy = ['kind' => 'copy', 'destinationId' => self::CLOUD];
        $check = ['kind' => 'check', 'startedAt' => '2026-03-15T08:00:00Z'];
        $damaged = [...$check, 'status' => 'failed', 'problem' => 'repository_errors'];
        $failing = fn (): array => $this->list($this->dayStarts('UTC'))->json('data.0.sets.0.failing');

        $this->report([[...$copy, 'status' => 'failed', 'problem' => 'storage_full'], $damaged, [...$damaged, 'destinationId' => self::CLOUD], []]);
        $all = [
            ['kind' => 'check', 'destination' => 'Office', 'status' => 'failed', 'startedAt' => '2026-03-15T08:00:00Z', 'problem' => 'repository_errors'],
            ['kind' => 'copy', 'destination' => 'Cloud', 'status' => 'failed', 'startedAt' => '2026-03-15T09:00:00Z', 'problem' => 'storage_full'],
            ['kind' => 'check', 'destination' => 'Cloud', 'status' => 'failed', 'startedAt' => '2026-03-15T08:00:00Z', 'problem' => 'repository_errors'],
        ];
        $this->assertSame($all, $failing());
        $this->assertSame($all, $this->details()->json('data.computer.sets.0.failing'));

        // The same set on another computer of the same person, where nothing is wrong.
        Computer::factory()->for($this->computer->user)->create(['name' => 'zzz', 'sets' => $this->computer->refresh()->sets, 'last_seen_at' => now()]);
        $this->list($this->dayStarts('UTC'))->assertJsonPath('data.1.sets.0.failing', []);

        // Nothing here says that it is better.
        $this->report([[...$copy, 'status' => 'skipped'], [...$check, 'status' => 'failed', 'problem' => 'repository_locked'], [...$check, 'status' => 'skipped']]);
        $this->assertSame($all, $failing());
        // Backups go there now, so an old copy says nothing any more.
        $sets = $this->computer->refresh()->sets;
        $this->computer->update(['sets' => [array_replace_recursive($sets[0], ['destinations' => [1 => ['primary' => true]]])]]);
        $this->assertSame([$all[0], $all[2]], $failing());
        $this->computer->update(['sets' => $sets]);
        $this->report([$copy, $check]);
        $this->assertSame([$all[2]], $failing());
        $this->report([[...$check, 'destinationId' => self::CLOUD]]);
        $this->assertSame([], $failing());
    }

    public function test_the_list_asks_the_database_as_often_for_many_computers_as_for_one(): void
    {
        $this->report([[]]);
        $count = function (): int {
            $this->computer->load('user');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->list($this->dayStarts('UTC'));

            $queries = array_column(DB::getQueryLog(), 'query');
            foreach (preg_grep('/\bruns\b/', $queries) as $query) {
                $this->assertMatchesRegularExpression('/ where .*computer_id. in \(/', $query, 'It must not read what other people\'s computers did.');
            }

            return count($queries);
        };
        $one = $count();
        Computer::factory()->count(5)->for($this->computer->user)->create(['sets' => $this->computer->refresh()->sets, 'last_seen_at' => now()]);

        $this->assertSame($one, $count());
    }

    public function test_the_list_has_days_only_when_asked_and_checks_them(): void
    {
        $this->report([[]]);
        $this->actingAs($this->computer->user);

        $answer = $this->getJson('/api/v1/computers')->assertOk();
        $this->assertDescribed($answer, 'get', '/api/v1/computers');
        $this->assertArrayNotHasKey('days', $answer->json('data.0.sets.0'));
        foreach (['', '1,2', implode(',', range(13, 0))] as $wrong) {
            $this->assertDescribed($this->getJson('/api/v1/computers?dayStarts='.$wrong)->assertUnprocessable(), 'get', '/api/v1/computers');
        }
    }

    public function test_silence_is_not_the_same_as_no_backup(): void
    {
        $this->report([['startedAt' => '2026-03-15T01:00:00Z']]);
        $this->travelTo('2026-03-18T12:00:00Z');

        // It was heard on the 15th, but not until the end of that day.
        $this->assertSame(['none', 'good', 'unknown', 'unknown', 'unknown'], array_slice($this->days(), -5));
        $this->computer->runs()->update(['listed_at' => '2026-03-14 01:00:00']);
        $this->assertSame(['none', 'good', 'unknown', 'unknown', 'unknown', 'unknown'], array_slice($this->days(), -6));
    }

    public function test_a_report_promised_for_later_is_not_a_report(): void
    {
        $this->travelTo('2026-03-12T12:00:00Z');
        $this->report([['startedAt' => '2026-03-12T01:00:00Z']], ['nextContactInSeconds' => 5 * 86400]);
        $this->travelTo('2026-03-15T12:00:00Z');

        $this->details()->assertJsonPath('data.computer.state', 'connected');
        $this->assertSame(['none', 'good', 'unknown', 'unknown', 'unknown'], array_slice($this->days(), -5));

        // Midnight is the first moment of the next day.
        $this->computer->refresh()->update(['last_seen_at' => '2026-03-13 23:59:59']);
        $this->assertSame(['good', 'unknown', 'unknown', 'unknown'], array_slice($this->days(), -4));
        $this->computer->update(['last_seen_at' => '2026-03-14 00:00:00']);
        $this->assertSame(['good', 'none', 'unknown', 'unknown'], array_slice($this->days(), -4));
        $this->computer->update(['last_seen_at' => '2026-03-15 00:00:00']);
        $this->assertSame(['good', 'none', 'none', 'none'], array_slice($this->days(), -4));
    }

    public function test_a_computer_that_missed_its_time_leaves_today_open(): void
    {
        $this->travelTo('2026-03-15T02:00:00Z');
        $this->report([['startedAt' => '2026-03-14T01:00:00Z']]);
        $this->assertSame(['good', 'none'], array_slice($this->days(), -2));

        $this->travelTo('2026-03-15T12:00:00Z');
        $this->assertSame(['good', 'unknown'], array_slice($this->days(), -2));
    }

    public function test_a_computer_that_cannot_read_its_history_leaves_days_open(): void
    {
        $this->travelTo('2026-03-12T12:00:00Z');
        $this->report([['startedAt' => '2026-03-12T01:00:00Z']]);
        $this->travelTo('2026-03-15T12:00:00Z');
        $this->report([], ['sets' => null]);

        $this->details()->assertJsonPath('data.computer.partialConfiguration', true)->assertJsonPath('data.computer.state', 'connected');
        $this->assertSame(['good', 'unknown', 'unknown', 'unknown'], array_slice($this->days(), -4));

        $this->report([]);
        $this->assertSame(['good', 'none', 'none', 'none'], array_slice($this->days(), -4));
    }

    public function test_a_history_that_is_still_arriving_leaves_days_open(): void
    {
        $this->report([['startedAt' => '2026-03-14T01:00:00Z']], ['moreRuns' => true]);

        $this->assertSame([...array_fill(0, 12, 'unknown'), 'good', 'unknown'], $this->days());
    }

    public function test_a_computer_without_a_report_and_a_disconnected_one_have_a_page_too(): void
    {
        $this->assertDescribed($this->details()->assertJsonPath('data.sets', [])->assertJsonPath('data.computer.state', 'new'), 'get', '/api/v1/computers/{id}');

        $this->report([[]]);
        $this->computer->refresh()->disconnect();
        $this->details()->assertJsonPath('data.computer.state', 'disconnected')->assertJsonPath('data.sets.0.destinations.0.lastGoodAt', '2026-03-15T09:00:00Z');
    }

    public function test_the_last_one_is_the_last_that_arrived_and_a_clock_ahead_counts_when_it_arrived(): void
    {
        $this->report([['startedAt' => '2036-01-01T00:00:00Z']]);
        $this->report([['status' => 'failed']]);
        // As the version before stored it, during an update.
        Run::query()->update(['listed_at' => null]);

        $this->assertSame([13], array_keys($this->days(), 'good'));
        $this->details()->assertJsonPath('data.sets.0.destinations.0.last.status', 'failed')
            ->assertJsonPath('data.sets.0.destinations.0.lastGoodAt', '2036-01-01T00:00:00Z');
    }

    /** @param list<int> $dayStarts */
    private function list(array $dayStarts): TestResponse
    {
        $answer = $this->withoutToken()->actingAs($this->computer->user)->getJson('/api/v1/computers?dayStarts='.implode(',', $dayStarts))->assertOk();
        $this->assertDescribed($answer, 'get', '/api/v1/computers');
        app(Request::class)->cookies->set('session', 'x');
        $this->assertRequestDescribed('get', '/api/v1/computers');

        return $answer;
    }

    private function details(string $timeZone = 'UTC'): TestResponse
    {
        $answer = $this->withoutToken()->actingAs($this->computer->user)
            ->getJson('/api/v1/computers/'.$this->computer->id.'?dayStarts='.implode(',', $this->dayStarts($timeZone)))->assertOk();
        // The test signs in without the cookie that a browser sends.
        app(Request::class)->cookies->set('session', 'x');
        $this->assertRequestDescribed('get', '/api/v1/computers/{id}');

        return $answer;
    }

    /** @return list<int> as the browser of someone in that time zone sends them */
    private function dayStarts(string $timeZone): array
    {
        $today = CarbonImmutable::now($timeZone)->startOfDay();

        return array_map(fn (int $ago): int => $today->subDays($ago)->startOfDay()->getTimestamp(), range(13, 0));
    }

    /** @return list<string> */
    private function days(string $timeZone = 'UTC'): array
    {
        return $this->details($timeZone)->json('data.sets.0.days');
    }

    /**
     * @param  list<array<string, mixed>>  $runs
     * @param  array<string, mixed>  $more
     */
    private function report(array $runs, array $more = []): void
    {
        $this->withToken(self::KEY)->postJson('/api/computer/v1/check-ins', [
            'sentAt' => now()->toIso8601ZuluString(), 'nextContactInSeconds' => 3600, 'name' => 'sams-laptop', 'platform' => 'linux', 'version' => '0.1.7',
            'needsAttention' => false,
            'sets' => [[
                'id' => self::SET, 'name' => 'Documents', 'schedule' => ['kind' => 'daily', 'hour' => 1, 'minute' => 0], 'needsAttention' => false,
                'running' => false, 'nextDue' => '2026-03-16T01:00:00Z', 'destinations' => [
                    ['id' => self::OFFICE, 'label' => 'Office', 'primary' => true],
                    ['id' => self::CLOUD, 'label' => 'Cloud', 'primary' => false, 'reachable' => false],
                ],
            ]],
            'runs' => array_map(fn (array $run): array => [
                'id' => 'run-'.++$this->run, 'groupId' => 'run', 'kind' => 'backup', 'setId' => self::SET, 'destinationId' => self::OFFICE,
                'status' => 'success', 'trigger' => 'scheduled', 'startedAt' => '2026-03-15T09:00:00Z', ...$run,
            ], $runs),
            ...$more,
        ])->assertNoContent();
    }
}
