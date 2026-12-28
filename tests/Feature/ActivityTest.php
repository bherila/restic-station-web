<?php

namespace Tests\Feature;

use App\Models\Computer;
use App\Models\Run;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ChecksDescription;
use Tests\TestCase;

/** The history that computers report, as their owner sees it. */
final class ActivityTest extends TestCase
{
    use ChecksDescription, RefreshDatabase;

    private const string ACTIVITY = '/api/v1/activity';

    private const string KEY = 'rsc_ccccccccccccccccccccccccccccccccccccccccccc';

    private const string SET = '6F9619FF-8B86-D011-B42D-00C04FC964FF';

    private const string OFFICE = '6F9619FF-8B86-D011-B42D-00C04FC964F0';

    private Computer $computer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-01T12:00:00Z');
        $this->computer = Computer::factory()->create(['name' => 'sams-laptop', 'key_hash' => hash('sha256', self::KEY)]);
    }

    public function test_the_owner_sees_what_a_computer_did(): void
    {
        $this->report([['id' => 'a', 'bytesAdded' => 38_000_000]]);

        $answer = $this->activity()->assertExactJson([
            'data' => [[
                'id' => Run::sole()->id,
                'computer' => ['id' => $this->computer->id, 'name' => 'sams-laptop', 'owner' => null],
                'kind' => 'backup',
                'set' => 'Documents',
                'destination' => 'Office',
                'status' => 'success',
                'problem' => null,
                'startedAt' => '2026-03-01T09:00:00Z',
                'bytesAdded' => 38_000_000,
            ]],
            'next' => null,
        ]);
        $this->assertDescribed($answer, 'get', self::ACTIVITY);
    }

    public function test_nobody_sees_the_history_of_someone_else(): void
    {
        $this->report([['id' => 'a']]);
        $other = Computer::factory()->create();

        $this->actingAs($other->user)->getJson(self::ACTIVITY)->assertExactJson(['data' => [], 'next' => null]);
        $this->assertDescribed($this->getJson(self::ACTIVITY.'?computer='.$this->computer->id)->assertNotFound(), 'get', self::ACTIVITY);
        // Nor whether there is such a run.
        $this->getJson(self::ACTIVITY.'?before='.Run::sole()->id)->assertNotFound();
        $this->getJson(self::ACTIVITY.'?before=999999')->assertNotFound();
    }

    public function test_it_needs_a_signed_in_person(): void
    {
        $this->assertDescribed($this->getJson(self::ACTIVITY)->assertUnauthorized(), 'get', self::ACTIVITY);
    }

    public function test_filters_leave_nothing_out(): void
    {
        $this->report([
            ['id' => 'a'],
            ['id' => 'b', 'status' => 'warning'],
            ['id' => 'c', 'status' => 'failed', 'problem' => 'storage_full'],
            ['id' => 'd', 'status' => 'skipped', 'kind' => 'copy'],
            ['id' => 'e', 'status' => 'postponed', 'kind' => 'defrost'],
            ['id' => 'g', 'status' => 'sUccess'],
        ]);
        $other = Computer::factory()->create(['user_id' => $this->computer->user_id]);
        $this->store($other, 'f', '2026-03-01 08:00:00');

        $this->assertSame(['g', 'e', 'd', 'c', 'b', 'a', 'f'], $this->shown());
        $this->assertSame(['g', 'e', 'd', 'c', 'b'], $this->shown('?result=not_good'));
        $this->assertSame(['a', 'f'], $this->shown('?result=good'));
        $this->assertSame(['f'], $this->shown('?computer='.strtoupper($other->id)));
        $this->assertSame([], $this->shown('?result=not_good&computer='.$other->id));
    }

    public function test_older_ones_come_page_by_page_without_gaps(): void
    {
        // Many at the same second, and stored in another order than they happened.
        foreach (range(1, 120) as $number) {
            $this->store($this->computer, "r$number", $number % 3 === 0 ? '2026-02-01 00:00:00' : now()->subMinutes($number * 37 % 101)->toDateTimeString());
        }
        $expected = Run::all()->sortBy([['listed_at', 'desc'], ['id', 'desc']])->pluck('run_id')->all();

        $seen = [];
        $next = '';
        for ($page = 1; $page <= 3; $page++) {
            $answer = $this->activity("?computer={$this->computer->id}$next");
            $this->assertDescribed($answer, 'get', self::ACTIVITY);
            $seen = [...$seen, ...$this->ids($answer)];
            $next = '&before='.$answer->json('next');
        }
        $this->assertNull($answer->json('next'));
        $this->assertSame($expected, $seen);
    }

    public function test_exactly_one_page_has_nothing_older(): void
    {
        foreach (range(1, 50) as $number) {
            $this->store($this->computer, "r$number", '2026-03-01 08:00:00');
        }

        $this->activity()->assertJsonCount(50, 'data')->assertJsonPath('next', null);
    }

    /** An old history arrives at once when a computer is connected, and belongs where it happened. */
    public function test_it_is_by_time_and_a_clock_that_was_ahead_does_not_stay_on_top(): void
    {
        $this->report([['id' => 'future', 'startedAt' => '2036-01-01T00:00:00Z']]);
        $this->travel(1)->hours();
        $this->report([['id' => 'old', 'startedAt' => '2025-01-01T00:00:00Z'], ['id' => 'new', 'startedAt' => '2026-03-01T12:30:00Z']]);

        $this->assertSame(['new', 'future', 'old'], $this->shown());
        // Sent again, it stays where it was, and says what the computer said.
        $this->travel(1)->hours();
        $this->report([['id' => 'future', 'startedAt' => '2036-01-01T00:00:00Z']]);
        $this->assertSame(['new', 'future', 'old'], $this->shown());
        $this->activity()->assertJsonPath('data.1.startedAt', '2036-01-01T00:00:00Z');
    }

    public function test_what_the_version_before_stored_during_an_update_is_not_lost(): void
    {
        $this->store($this->computer, 'new', '2026-03-01 11:00:00');
        foreach (range(1, 60) as $number) {
            $this->store($this->computer, "r$number", $number === 60 ? '2036-01-01 00:00:00' : '2026-03-01 07:00:00');
        }
        // The one from a clock that was ahead arrived before the new one happened.
        Run::where('run_id', '!=', 'new')->update(['listed_at' => null, 'created_at' => '2026-03-01 10:00:00']);

        $first = $this->activity();
        $shown = [...$this->ids($first), ...$this->shown('?before='.$first->json('next'))];

        $this->assertSame(['new', 'r60', 'r59'], array_slice($shown, 0, 3));
        $this->assertCount(61, array_unique($shown));
    }

    public function test_history_stays_and_keeps_its_names(): void
    {
        $this->report([['id' => 'a']]);
        $this->report([], [['name' => 'Papers']]);
        $this->activity()->assertJsonPath('data.0.set', 'Papers')->assertJsonPath('data.0.destination', 'Office');

        // The set is gone. A computer that sends the run again doesn't know the name any more.
        $this->report([['id' => 'a']], []);
        $this->activity()->assertJsonPath('data.0.set', 'Documents')->assertJsonPath('data.0.destination', 'Office');
        $this->report([['id' => 'b', 'setId' => (string) Str::uuid()]], []);
        $this->activity()->assertJsonPath('data.0.set', null)->assertJsonPath('data.0.destination', null);

        $this->computer->refresh()->disconnect();
        $this->activity()->assertJsonCount(2, 'data');
    }

    public function test_an_unknown_filter_is_refused(): void
    {
        $this->actingAs($this->computer->user);
        foreach (['computer=x', 'result=bad', 'before=0', 'before=x', 'before[]=1', 'computer[]=1', 'before=99999999999999999999'] as $query) {
            $this->assertDescribed($this->getJson(self::ACTIVITY."?$query")->assertUnprocessable(), 'get', self::ACTIVITY);
        }
    }

    private function activity(string $query = ''): TestResponse
    {
        return $this->withoutToken()->actingAs($this->computer->user)->getJson(self::ACTIVITY.$query)->assertOk();
    }

    /** @return list<string> */
    private function shown(string $query = ''): array
    {
        return $this->ids($this->activity($query));
    }

    /** @return list<string> the computer's own ids */
    private function ids(TestResponse $answer): array
    {
        $ids = Run::pluck('run_id', 'id');

        return array_map(fn (array $run): string => $ids[$run['id']], $answer->json('data'));
    }

    private function store(Computer $computer, string $id, string $startedAt): void
    {
        $computer->runs()->create([
            'run_id' => $id, 'group_id' => $id, 'kind' => 'backup', 'set_id' => strtolower(self::SET), 'destination_id' => strtolower(self::OFFICE),
            'status' => 'success', 'trigger' => 'scheduled', 'started_at' => $startedAt, 'listed_at' => min($startedAt, now()->toDateTimeString()),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $runs
     * @param  list<array<string, mixed>>  $sets
     */
    private function report(array $runs, array $sets = [[]]): void
    {
        $this->withToken(self::KEY)->postJson('/api/computer/v1/check-ins', [
            'sentAt' => now()->toIso8601ZuluString(), 'nextContactInSeconds' => 3600, 'name' => 'sams-laptop', 'platform' => 'linux', 'version' => '0.1.7',
            'needsAttention' => false,
            'sets' => array_map(fn (array $set): array => [
                'id' => self::SET, 'name' => 'Documents', 'schedule' => ['kind' => 'daily'], 'needsAttention' => false, 'running' => false,
                'destinations' => [['id' => self::OFFICE, 'label' => 'Office', 'primary' => true]], ...$set,
            ], $sets),
            'runs' => array_map(fn (array $run): array => [
                'groupId' => $run['id'], 'kind' => 'backup', 'setId' => self::SET, 'destinationId' => self::OFFICE, 'status' => 'success',
                'trigger' => 'scheduled', 'startedAt' => '2026-03-01T09:00:00Z', ...$run,
            ], $runs),
        ])->assertNoContent();
    }
}
