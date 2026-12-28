<?php

namespace Tests\Feature;

use App\Models\Computer;
use App\Models\Run;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ChecksDescription;
use Tests\TestCase;

/** What a connected computer reports, and what its owner then sees. */
final class CheckInTest extends TestCase
{
    use ChecksDescription, RefreshDatabase;

    private const string CHECK_INS = '/api/computer/v1/check-ins';

    private const string KEY = 'rsc_ccccccccccccccccccccccccccccccccccccccccccc';

    private const string SET = '6F9619FF-8B86-D011-B42D-00C04FC964FF';

    private const string DESTINATION = '6f9619ff-8b86-d011-b42d-00c04fc964f0';

    private Computer $computer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-01T12:00:00Z');
        $this->computer = Computer::factory()->create(['key_hash' => hash('sha256', self::KEY)]);
    }

    public function test_a_check_in_is_what_the_owner_sees(): void
    {
        $this->assertDescribed($this->checkIn()->assertNoContent(), 'post', self::CHECK_INS);
        $this->assertRequestDescribed('post', self::CHECK_INS);

        $answer = $this->asOwner()->getJson('/api/v1/computers')->assertOk();
        $this->assertDescribed($answer, 'get', '/api/v1/computers');
        $answer->assertExactJson(['data' => [[
            'id' => $this->computer->id,
            'name' => 'sams-laptop',
            'owner' => null,
            'mayDisconnect' => true,
            'mayRemove' => false,
            'platform' => 'linux',
            'version' => '0.1.7',
            'state' => 'connected',
            'moreRuns' => false,
            'overdueKnown' => true,
            'partialConfiguration' => false,
            'silentAfterDays' => null,
            'connectedAt' => '2026-03-01T12:00:00Z',
            'lastSeenAt' => '2026-03-01T12:00:00Z',
            'needsAttention' => false,
            'sets' => [[
                'id' => self::SET,
                'name' => 'Documents',
                'needsAttention' => false,
                'running' => false,
                'overdue' => [],
                'failing' => [],
                'lastBackup' => ['status' => 'success', 'startedAt' => '2026-03-01T09:30:00Z', 'problem' => null],
            ]],
        ]]]);
    }

    public function test_sending_a_run_again_corrects_it_and_adds_nothing(): void
    {
        $this->checkIn(['runs' => [self::backup(), self::backup(['id' => 'second', 'status' => 'failed', 'problem' => 'storage_full'])]]);
        $this->checkIn(['runs' => [self::backup(), self::backup(['id' => 'second', 'status' => 'warning'])]])->assertNoContent();

        $this->assertSame(['success', 'warning'], Run::orderBy('id')->pluck('status')->all());
        $this->assertNull(Run::where('run_id', 'second')->sole()->problem);
    }

    public function test_a_computer_that_is_connected_again_goes_on_with_its_history(): void
    {
        $history = [self::backup(['id' => 'first', 'bytesAdded' => 5]), self::backup(['id' => 'second', 'status' => 'failed']), self::backup(['id' => 'third'])];
        $this->checkIn(['runs' => $history]);
        $ids = Run::orderBy('id')->pluck('id')->all();
        // With the same history, but one belongs to someone else, and one still reports.
        $theirs = Computer::factory()->create(['disconnected_at' => now(), 'key_hash' => null]);
        $clone = Computer::factory()->for($this->computer->user)->create();
        foreach ([$theirs, $clone] as $other) {
            Run::each(fn (Run $run) => $run->computer_id === $this->computer->id ? Run::create(['computer_id' => $other->id] + $run->replicate()->getAttributes()) : null);
        }

        $again = $this->connectAgain(silentAfterDays: 14);
        // It may have nothing to tell at first.
        $this->checkIn(['runs' => []])->assertNoContent();
        $this->assertModelExists($this->computer);
        $history[1]['status'] = 'warning';
        $this->checkIn(['runs' => array_slice($history, 0, 2), 'moreRuns' => true])->assertNoContent();
        $this->checkIn(['runs' => [$history[2], self::backup(['id' => 'fourth'])]])->assertNoContent();

        $this->assertModelMissing($this->computer);
        $this->assertSame([['first', 'success'], ['second', 'warning'], ['third', 'success'], ['fourth', 'success']],
            $again->runs()->orderBy('id')->get()->map(fn (Run $run): array => [$run->run_id, $run->status])->all());
        $this->assertSame($ids, $again->runs()->orderBy('id')->limit(3)->pluck('id')->all(), 'In the order in which they ended.');
        $this->assertSame(14, $again->refresh()->silent_after_days);
        $this->assertSame([3, 3], [$theirs->runs()->count(), $clone->runs()->count()]);
        $this->actingAs($again->user)->getJson('/api/v1/activity')->assertJsonCount(7, 'data');
    }

    public function test_a_corrected_run_that_comes_later_the_next_time_is_no_other_history(): void
    {
        $history = [self::backup(['id' => 'first']), self::backup(['id' => 'second']), self::backup(['id' => 'third'])];
        $this->checkIn(['runs' => $history]);
        $again = $this->connectAgain();

        $this->checkIn(['runs' => [$history[1], $history[0], $history[2], self::backup(['id' => 'fourth'])]])->assertNoContent();

        $this->assertModelMissing($this->computer);
        $this->assertSame(4, $again->runs()->count());
    }

    /** @param  list<array<string, mixed>>  $runs */
    #[DataProvider('otherHistories')]
    public function test_a_computer_with_another_history_is_another_computer(array $runs): void
    {
        $this->checkIn(['runs' => [self::backup(['id' => 'first', 'bytesAdded' => 5]), self::backup(['id' => 'second']), self::backup(['id' => 'third'])]]);
        $again = $this->connectAgain();

        $this->checkIn(['runs' => $runs])->assertNoContent();

        $this->assertSame(3, $this->computer->runs()->count());
        $this->assertSame(count($runs), $again->runs()->count());
        // Later reports are its own, whatever is in them.
        $this->checkIn(['runs' => [self::backup(['id' => 'first', 'bytesAdded' => 5])]])->assertNoContent();
        $this->assertModelExists($this->computer);
    }

    /** @return array<string, array{list<array<string, mixed>>}> */
    public static function otherHistories(): array
    {
        $first = self::backup(['id' => 'first', 'bytesAdded' => 5]);

        return [
            'another size' => [[self::backup(['id' => 'first', 'bytesAdded' => 6])]],
            'another end' => [[self::backup(['id' => 'first', 'bytesAdded' => 5, 'endedAt' => '2026-03-01T09:31:01Z'])]],
            'another one at the start' => [[self::backup(['id' => 'other']), $first]],
            'another one between' => [[$first, self::backup(['id' => 'other']), self::backup(['id' => 'second'])]],
            'a later one differs' => [[$first, self::backup(['id' => 'second', 'filesNew' => 99])]],
            'a count that is not known' => [[self::backup(['id' => 'first', 'bytesAdded' => 5, 'filesChanged' => null])]],
            'not from the start' => [[self::backup(['id' => 'second']), self::backup(['id' => 'third'])]],
            'all it has, and less than was known' => [[$first, self::backup(['id' => 'second'])]],
            'a new one before all is known' => [[$first, self::backup(['id' => 'second']), self::backup(['id' => 'fourth'])]],
        ];
    }

    public function test_a_copy_of_a_computer_that_still_reports_takes_nothing_from_it(): void
    {
        $this->checkIn();
        $copy = Computer::factory()->for($this->computer->user)->create(['key_hash' => hash('sha256', 'rsc_'.str_repeat('d', 43))]);

        $this->withToken('rsc_'.str_repeat('d', 43))->postJson(self::CHECK_INS, self::report())->assertNoContent();

        $this->assertModelExists($this->computer);
        $this->assertSame([1, 1], [$this->computer->runs()->count(), $copy->runs()->count()]);
    }

    #[DataProvider('partsOfARun')]
    public function test_every_part_of_a_run_has_to_be_the_same(array $other): void
    {
        $this->checkIn();
        $again = $this->connectAgain();

        $this->checkIn(['runs' => [self::backup($other)]])->assertNoContent();

        $this->assertSame([1, 1], [$this->computer->runs()->count(), $again->runs()->count()]);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function partsOfARun(): iterable
    {
        foreach (['groupId' => 'other', 'trigger' => 'manual', 'kind' => 'copy', 'setId' => self::DESTINATION, 'destinationId' => self::SET,
            'startedAt' => '2026-03-01T09:30:01Z', 'endedAt' => null, 'filesNew' => 4, 'filesChanged' => null, 'bytesAdded' => 0] as $part => $other) {
            yield $part => [[$part => $other]];
        }
    }

    public function test_a_computer_that_was_never_backed_up_does_not_take_over_the_backups_of_another(): void
    {
        // With the same configuration, both failed at the same second, because the destination was off.
        $failed = self::backup(['status' => 'failed', 'filesNew' => null, 'filesChanged' => null, 'bytesAdded' => null, 'problem' => 'destination_offline']);
        $this->checkIn(['runs' => [$failed, self::backup(['id' => 'second'])]]);
        $this->connectAgain();

        $this->checkIn(['runs' => [$failed]])->assertNoContent();

        $this->assertEqualsCanonicalizing(['success', 'failed'],
            array_map(fn (array $computer): string => $computer['sets'][0]['lastBackup']['status'], $this->asOwner()->getJson('/api/v1/computers')->json('data')));
    }

    public function test_a_report_from_the_middle_of_a_history_takes_nothing_over(): void
    {
        $this->checkIn(['runs' => [self::backup(['id' => 'first']), self::backup(['id' => 'second']), self::backup(['id' => 'third'])]]);
        $this->connectAgain();

        $this->checkIn(['runs' => [self::backup(['id' => 'second'])], 'moreRuns' => true])->assertNoContent();

        $this->assertSame(3, $this->computer->runs()->count());
    }

    public function test_a_history_begins_with_what_arrived_first(): void
    {
        // Their ids and times say otherwise.
        $history = [self::backup(['id' => 'b']), self::backup(['id' => 'c', 'startedAt' => '2026-03-01T08:00:00Z']), self::backup(['id' => 'a', 'startedAt' => '2026-03-01T07:00:00Z'])];
        $this->checkIn(['runs' => $history]);
        $this->connectAgain();

        $this->checkIn(['runs' => array_slice($history, 0, 2), 'moreRuns' => true])->assertNoContent();

        $this->assertModelMissing($this->computer);
    }

    public function test_only_the_first_runs_of_a_computer_tell_who_it_is(): void
    {
        $history = [self::backup(['id' => 'first']), self::backup(['id' => 'second'])];
        $this->checkIn(['runs' => $history]);
        $this->connectAgain();

        $this->checkIn(['runs' => [self::backup(['id' => 'other'])]])->assertNoContent();
        $this->checkIn(['runs' => $history])->assertNoContent();

        $this->assertSame(2, $this->computer->runs()->count());
    }

    public function test_time_without_contact_does_not_make_anything_overdue_after_connecting_again(): void
    {
        $due = fn (array $runs): array => ['sets' => [[...self::report()['sets'][0], 'nextDue' => '2026-03-01T11:00:00Z']], 'sentAt' => now()->toIso8601ZuluString(), 'runs' => $runs];
        $this->checkIn($due([self::backup()]))->assertNoContent();
        $this->travel(10)->hours();
        $again = $this->connectAgain();

        $this->checkIn($due([]))->assertNoContent();
        $this->checkIn($due([self::backup()]))->assertNoContent();

        $this->assertModelMissing($this->computer);
        $this->assertSame([false], array_column($again->refresh()->work, 'late'));
    }

    public function test_what_was_overdue_still_is_after_connecting_again(): void
    {
        $late = ['sets' => [[...self::report()['sets'][0], 'nextDue' => '2026-03-01T11:00:00Z']]];
        foreach ([0, 1, 1, 1] as $hours) {
            $this->travel($hours)->hours();
            $this->checkIn([...$late, 'sentAt' => now()->toIso8601ZuluString()])->assertNoContent();
        }
        $overdue = fn (): array => collect($this->asOwner()->getJson('/api/v1/computers')->json('data'))->firstWhere('state', 'connected')['sets'][0]['overdue'];
        $this->assertCount(1, $overdue());
        $this->connectAgain();

        $this->checkIn([...$late, 'sentAt' => now()->toIso8601ZuluString()])->assertNoContent();
        $this->assertCount(1, $overdue());

        $this->checkIn([...$late, 'sentAt' => now()->toIso8601ZuluString(), 'runs' => [self::backup(['id' => 'second', 'startedAt' => '2026-03-01T14:30:00Z'])]]);
        $this->assertSame([], $overdue());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_of_two_old_ones_with_the_same_history_the_last_goes_on(bool $firstIsLast): void
    {
        // Both from before this server put them together.
        $this->checkIn();
        $other = Computer::factory()->for($this->computer->user)->create(['disconnected_at' => $firstIsLast ? now()->subYear() : now()->addSecond(), 'key_hash' => null]);
        Run::create(['computer_id' => $other->id] + Run::sole()->replicate()->getAttributes());
        $again = $this->connectAgain(silentAfterDays: 7);
        $other->update(['silent_after_days' => 1]);
        $again->update(['silent_after_days' => 30]);

        $this->checkIn()->assertNoContent();

        $this->assertSame([$firstIsLast, ! $firstIsLast], [$this->computer->fresh() === null, $other->fresh() === null]);
        $this->assertSame(1, $again->runs()->count());
        $this->assertSame(30, $again->refresh()->silent_after_days, 'What someone chose for the new one stays.');
    }

    public function test_two_computers_can_use_the_same_run_id(): void
    {
        $this->checkIn();
        $other = Computer::factory()->create(['key_hash' => hash('sha256', 'rsc_'.str_repeat('d', 43))]);
        $this->withToken('rsc_'.str_repeat('d', 43))->postJson(self::CHECK_INS, self::report(['runs' => [self::backup(['status' => 'failed'])]]))->assertNoContent();

        $this->assertSame('success', $this->computer->runs()->sole()->status);
        $this->assertSame('failed', $other->runs()->sole()->status);
    }

    public function test_the_last_backup_is_the_last_that_arrived(): void
    {
        // The clock was once ten years ahead. That must not hide every failure after it.
        $this->checkIn(['runs' => [self::backup(['id' => 'ahead', 'startedAt' => '2036-03-01T10:00:00Z'])]]);
        $this->checkIn(['runs' => [
            self::backup(['id' => 'later', 'status' => 'failed', 'problem' => 'storage_full', 'startedAt' => '2026-03-01T10:00:00Z']),
            self::backup(['id' => 'copy', 'kind' => 'copy', 'startedAt' => '2026-03-01T11:00:00Z']),
        ]]);
        $this->checkIn(['runs' => [self::backup(['id' => 'ahead', 'startedAt' => '2036-03-01T10:00:00Z'])]]);

        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.sets.0.lastBackup', [
            'status' => 'failed', 'startedAt' => '2026-03-01T10:00:00Z', 'problem' => 'storage_full',
        ]);
    }

    /** One odd entry must not stop everything else the computer has to say. */
    public function test_odd_names_and_old_dates_are_stored_and_not_refused(): void
    {
        $report = self::report(['name' => ' ', 'version' => '']);
        $report['sets'][0]['name'] = str_repeat('👨‍👩‍👧', 100);
        $report['sets'][0]['destinations'][0]['label'] = "\u{200b}";
        $report['runs'] = [self::backup(['startedAt' => '0001-01-01T00:00:00Z', 'endedAt' => '1969-01-01T00:00:00Z'])];
        $this->withToken(self::KEY)->postJson(self::CHECK_INS, $report)->assertNoContent();

        $this->computer->refresh();
        $this->assertSame(['Unnamed', 'Unnamed'], [$this->computer->name, $this->computer->version]);
        $this->assertSame(200, mb_strlen($this->computer->sets[0]['name']));
        $this->assertSame('Unnamed', $this->computer->sets[0]['destinations'][0]['label']);
        $this->assertSame('1970-01-01 00:00:00', Run::sole()->started_at->toDateTimeString());
    }

    public function test_thousands_of_entries_are_refused_at_once(): void
    {
        $report = self::report();
        $destinations = [...$report['sets'][0], 'destinations' => array_fill(0, 20_000, [])];
        foreach ([['runs' => array_fill(0, 20_000, [])], ['sets' => array_fill(0, 20_000, [])], ['sets' => [$destinations]]] as $changes) {
            $start = microtime(true);
            $this->checkIn($changes)->assertUnprocessable();
            $this->assertLessThan(1, microtime(true) - $start);
        }
    }

    public function test_a_check_in_that_began_before_a_disconnect_stores_nothing(): void
    {
        // Between the key check and the first write.
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'from "users"') || str_contains($query->sql, 'from `users`')) {
                DB::table('computers')->update(['key_hash' => null, 'disconnected_at' => now()]);
            }
        });

        $this->checkIn()->assertUnauthorized()->assertJsonPath('code', 'not_connected');
        $this->assertDatabaseCount('runs', 0);
    }

    /** File names and error text must not end up here, even from a computer that sends them by mistake. */
    public function test_only_the_described_fields_are_kept(): void
    {
        $report = self::report(['errorText' => '/home/sam/secret-1']);
        $report['sets'][0]['sources'] = ['/home/sam/secret-2'];
        $report['sets'][0]['destinations'][0]['path'] = 'sftp:sam@secret-3';
        $report['sets'][0]['schedule']['note'] = 'secret-4';
        $report['runs'][0]['errorSummary'] = 'could not read secret-5';
        $this->withToken(self::KEY)->postJson(self::CHECK_INS, $report)->assertNoContent();

        $stored = json_encode([DB::table('computers')->get(), DB::table('runs')->get()]);
        $this->assertStringContainsString('Documents', $stored);
        $this->assertStringNotContainsString('secret-', $stored);
    }

    public function test_a_problem_must_be_a_category_and_not_a_text(): void
    {
        $answer = $this->checkIn(['runs' => [self::backup(['problem' => 'no space left on /home/sam'])]]);

        $this->assertDescribed($answer->assertUnprocessable(), 'post', self::CHECK_INS);
        $this->assertDatabaseCount('runs', 0);
        $this->assertNull($this->computer->refresh()->last_seen_at);
    }

    public function test_words_from_a_newer_computer_are_accepted(): void
    {
        $this->checkIn(['platform' => 'freebsd', 'runs' => [self::backup(['kind' => 'verify', 'status' => 'postponed', 'problem' => 'too_warm'])]])
            ->assertNoContent();

        $this->assertSame('verify', Run::sole()->kind);
    }

    public function test_a_computer_with_no_sets_and_no_runs_can_check_in(): void
    {
        $this->checkIn(['sets' => [], 'runs' => [], 'nextContactInSeconds' => null])->assertNoContent();

        $this->assertSame('connected', $this->computer->refresh()->state());
    }

    public function test_a_computer_that_cannot_read_its_sets_keeps_them_here(): void
    {
        $sets = self::report()['sets'];
        $sets[0]['running'] = true;
        $this->checkIn(['sets' => $sets]);
        $this->checkIn(['sets' => null])->assertNoContent();
        $this->assertRequestDescribed('post', self::CHECK_INS);

        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.needsAttention', true)
            ->assertJsonPath('data.0.sets.0.name', 'Documents')->assertJsonPath('data.0.sets.0.running', false);
    }

    public function test_run_ids_that_differ_in_case_are_different_runs(): void
    {
        $this->checkIn(['runs' => [self::backup(['id' => 'RunA']), self::backup(['id' => 'runa'])]]);
        $this->assertDatabaseCount('runs', 2);
    }

    public function test_it_says_when_nobody_can_tell_what_is_overdue(): void
    {
        foreach ([[], ['sentAt' => '2026-03-01T12:11:00Z'], ['nextContactInSeconds' => null], ['moreRuns' => true], ['partialConfiguration' => true]] as $number => $report) {
            $this->checkIn($report)->assertNoContent();
            $answer = $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.overdueKnown', $number === 0);
            $this->assertDescribed($answer, 'get', '/api/v1/computers');
        }
    }

    public function test_a_wrong_clock_does_not_change_when_we_expect_the_next_check_in(): void
    {
        $this->checkIn(['sentAt' => '2036-03-01T12:00:00Z'])->assertNoContent();

        $this->computer->refresh();
        $this->assertSame('2026-03-01 13:00:00', $this->computer->next_contact_by->toDateTimeString());
        $this->assertGreaterThan(300_000_000, $this->computer->clock_ahead_seconds);
    }

    public function test_silence_is_a_state_of_its_own(): void
    {
        $this->assertSame('new', $this->computer->state());
        $this->checkIn();

        $this->travel(59)->minutes();
        $this->assertSame('connected', $this->computer->refresh()->state());
        $this->travel(2)->minutes();
        $this->computer->update(['silent_after_days' => 30]);
        $this->assertSame('silent', $this->computer->refresh()->state());
    }

    public function test_late_reports_are_distinct_from_history_still_in_flight(): void
    {
        $this->checkIn();
        $this->travel(2)->hours();
        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.state', 'silent');
        foreach ([true, false] as $pending) {
            $this->checkIn(['moreRuns' => $pending])->assertNoContent();
            $response = $this->asOwner()->getJson('/api/v1/computers')
                ->assertJsonPath('data.0.state', 'connected')->assertJsonPath('data.0.moreRuns', $pending);
            $this->assertDescribed($response, 'get', '/api/v1/computers');
        }
    }

    public function test_incomplete_inventory_and_incomplete_history_are_independent(): void
    {
        $set = self::report()['sets'][0];
        $atLimit = array_fill(0, 200, $set);
        foreach ($atLimit as &$item) {
            $item['id'] = (string) Str::uuid();
        }
        unset($item);
        $this->checkIn(['sets' => [...$atLimit, $set]])->assertUnprocessable();
        foreach ([
            [['sets' => $atLimit], true],
            [['sets' => $atLimit, 'partialConfiguration' => false], false],
            [['sets' => [[...$set, 'destinations' => array_fill(0, 50, $set['destinations'][0])]]], true],
            [['sets' => [[...$set, 'destinations' => array_fill(0, 10, $set['destinations'][0])]]], true],
            [['sets' => null, 'partialConfiguration' => false], true],
            [['partialConfiguration' => true], true],
            [['moreRuns' => true], false],
        ] as [$changes, $partial]) {
            $this->checkIn($changes)->assertNoContent();
            $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.partialConfiguration', $partial);
        }
        $this->checkIn(['partialConfiguration' => 1])->assertUnprocessable();
    }

    public function test_nobody_reaches_another_persons_computer(): void
    {
        $this->checkIn();
        $this->actingAs(User::factory()->create());

        $this->withoutToken()->getJson('/api/v1/computers')->assertOk()->assertExactJson(['data' => []]);
        $answer = $this->deleteJson('/api/v1/computers/'.$this->computer->id)->assertNotFound();
        $this->assertDescribed($answer, 'delete', '/api/v1/computers/{id}');
        $this->checkIn()->assertNoContent();
    }

    public function test_the_owner_can_disconnect_it_and_keeps_its_history(): void
    {
        $this->checkIn();
        $address = '/api/v1/computers/'.$this->computer->id;
        $this->assertDescribed($this->asOwner()->deleteJson($address)->assertNoContent(), 'delete', '/api/v1/computers/{id}');
        $this->deleteJson($address)->assertNoContent();

        $refused = $this->checkIn()->assertUnauthorized()->assertJsonPath('code', 'not_connected');
        $this->assertDescribed($refused, 'post', self::CHECK_INS);
        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.state', 'disconnected')
            ->assertJsonPath('data.0.sets.0.lastBackup.status', 'success');
    }

    public function test_the_pages_need_a_signed_in_person(): void
    {
        $this->assertDescribed($this->getJson('/api/v1/computers')->assertUnauthorized(), 'get', '/api/v1/computers');
        $this->deleteJson('/api/v1/computers/'.$this->computer->id)->assertUnauthorized();
        $this->postJson('/api/v1/connections/find', ['code' => 'x'])->assertUnauthorized();
        $this->postJson('/api/v1/connections/claim', ['code' => 'x'])->assertUnauthorized();
        $this->getJson('/api/v1/connections/'.$this->computer->id)->assertUnauthorized();
        // A computer's key opens its own API only.
        $this->withToken(self::KEY)->getJson('/api/v1/computers')->assertUnauthorized();
    }

    public function test_a_very_large_check_in_is_refused(): void
    {
        $answer = $this->checkIn(['name' => str_repeat('a', 1_000_001)])->assertStatus(413);

        $this->assertDescribed($answer, 'post', self::CHECK_INS);
    }

    public function test_a_full_check_in_is_accepted(): void
    {
        $runs = array_map(fn (int $i): array => self::backup(['id' => "run-$i"]), range(1, 200));
        $this->checkIn(['runs' => $runs])->assertNoContent();

        $this->assertDatabaseCount('runs', 200);
        $this->checkIn(['runs' => [...$runs, self::backup()]])->assertUnprocessable();
    }

    /** The same computer with a new key, although this test uses the old one's text. */
    private function connectAgain(?int $silentAfterDays = null): Computer
    {
        $this->computer->refresh()->update(['silent_after_days' => $silentAfterDays]);
        $this->computer->disconnect();

        return Computer::factory()->for($this->computer->user)->create(['key_hash' => hash('sha256', self::KEY)]);
    }

    private function asOwner(): static
    {
        return $this->withoutToken()->actingAs($this->computer->user);
    }

    /** @param  array<string, mixed>  $changes */
    private function checkIn(array $changes = []): TestResponse
    {
        return $this->withToken(self::KEY)->postJson(self::CHECK_INS, self::report($changes));
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function report(array $changes = []): array
    {
        return [
            'sentAt' => '2026-03-01T12:00:00Z',
            'nextContactInSeconds' => 3600,
            'name' => 'sams-laptop',
            'platform' => 'linux',
            'version' => '0.1.7',
            'needsAttention' => false,
            'sets' => [[
                'id' => self::SET,
                'name' => 'Documents',
                'schedule' => ['kind' => 'everyMinutes', 'minutes' => 30],
                'needsAttention' => false,
                'running' => false,
                'nextDue' => '2026-03-01T12:30:00Z',
                'destinations' => [['id' => self::DESTINATION, 'label' => 'Office', 'primary' => true, 'reachable' => null]],
            ]],
            'runs' => [self::backup()],
            ...$changes,
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function backup(array $changes = []): array
    {
        return [
            'id' => '20260301T093000Z-backup-6f9619ff',
            'groupId' => '20260301T093000Z-backup-6f9619ff',
            'kind' => 'backup',
            'setId' => self::SET,
            'destinationId' => self::DESTINATION,
            'status' => 'success',
            'trigger' => 'scheduled',
            'startedAt' => '2026-03-01T09:30:00Z',
            'endedAt' => '2026-03-01T09:31:00Z',
            'filesNew' => 3,
            'filesChanged' => 0,
            'bytesAdded' => 5_000_000_000,
            'problem' => null,
            ...$changes,
        ];
    }
}
