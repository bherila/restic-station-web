<?php

namespace Tests\Feature;

use App\Models\Computer;
use App\Models\Run;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->assertSame(['2026-03-02', '2026-03-15'], [$set['days'][0]['date'], $set['days'][13]['date']]);
        $this->assertSame([...array_fill(0, 11, 'none'), 'good', 'not_good', 'none'], array_column($set['days'], 'state'));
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
        $this->getJson($address.'?timeZone[]=x')->assertNotFound();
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
        $this->assertSame([12], array_keys($this->days('?timeZone=Pacific/Auckland'), 'good'));
        $this->assertSame('2026-03-16', $this->details('?timeZone=Pacific/Auckland')->json('data.sets.0.days.13.date'));
        // Los Angeles changed its clocks on the 8th: 00:30 there is 08:30 before and 07:30 after.
        Run::query()->delete();
        $this->report([['startedAt' => '2026-03-07T08:30:00Z'], ['startedAt' => '2026-03-10T07:30:00Z']]);
        $days = array_column($this->details('?timeZone=America/Los_Angeles')->json('data.sets.0.days'), 'state', 'date');
        $this->assertSame(['2026-03-07', '2026-03-10'], array_keys($days, 'good'));
        $this->assertCount(14, $days);
    }

    public function test_a_time_zone_that_the_server_does_not_know_is_utc(): void
    {
        $this->report([['startedAt' => '2026-03-14T23:30:00Z']]);

        foreach (['', '?timeZone=Mars/Olympus', '?timeZone=', '?timeZone=%2B05:00'] as $query) {
            $this->assertSame([12], array_keys($this->days($query), 'good'));
        }
        $this->details('?timeZone=Asia/Calcutta')->assertOk();
        $answer = $this->getJson('/api/v1/computers/'.$this->computer->id.'?timeZone='.str_repeat('x', 65))->assertUnprocessable();
        $this->assertDescribed($answer, 'get', '/api/v1/computers/{id}');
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

    private function details(string $query = ''): TestResponse
    {
        return $this->withoutToken()->actingAs($this->computer->user)->getJson('/api/v1/computers/'.$this->computer->id.$query)->assertOk();
    }

    /** @return list<string> */
    private function days(string $query = ''): array
    {
        return array_column($this->details($query)->json('data.sets.0.days'), 'state');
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
