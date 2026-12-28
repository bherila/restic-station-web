<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\Computer;
use App\Models\Run;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ChecksDescription;
use Tests\TestCase;

/** Who can see and do what with whose computers. */
final class PeopleTest extends TestCase
{
    use ChecksDescription, RefreshDatabase;

    private User $manager;

    private User $carer;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = User::factory()->create(['name' => 'Alex Rivera', 'is_manager' => true]);
        $this->carer = User::factory()->create(['name' => 'Robin Rivera']);
        $this->person = User::factory()->create(['name' => 'Sam Rivera']);
        $this->other = User::factory()->create(['name' => 'Kim Example']);
        DB::table('looks_after')->insert(['carer_id' => $this->carer->id, 'person_id' => $this->person->id]);
        foreach ([$this->manager, $this->carer, $this->person, $this->other] as $owner) {
            $computer = Computer::factory()->for($owner)->create(['name' => strtolower(strtok($owner->name, ' ')).'s-laptop']);
            Run::create(['computer_id' => $computer->id, 'run_id' => fake()->uuid(), 'group_id' => fake()->uuid(), 'kind' => 'backup', 'trigger' => 'scheduled',
                'set_id' => fake()->uuid(), 'destination_id' => fake()->uuid(), 'started_at' => now()->subHour(), 'ended_at' => now()->subHour(), 'status' => 'success']);
        }
    }

    /** @return array<string, array{string, list<string>, list<string>}> */
    public static function viewers(): array
    {
        return [
            'a manager' => ['manager', ['alexs-laptop', 'kims-laptop', 'robins-laptop', 'sams-laptop'], ['alexs-laptop', 'kims-laptop', 'robins-laptop', 'sams-laptop']],
            'someone who looks after another' => ['carer', ['robins-laptop', 'sams-laptop'], ['robins-laptop']],
            'someone who is looked after' => ['person', ['sams-laptop'], ['sams-laptop']],
            'someone else' => ['other', ['kims-laptop'], ['kims-laptop']],
        ];
    }

    /**
     * @param  list<string>  $seen
     * @param  list<string>  $theirsToDisconnect
     */
    #[DataProvider('viewers')]
    public function test_every_address_shows_exactly_what_the_role_allows(string $who, array $seen, array $theirsToDisconnect): void
    {
        $viewer = $this->{$who};
        $this->actingAs($viewer);

        $list = $this->getJson('/api/v1/computers')->assertOk();
        $this->assertDescribed($list, 'get', '/api/v1/computers');
        $this->assertSame($seen, collect($list->json('data'))->pluck('name')->sort()->values()->all());
        $activity = $this->getJson('/api/v1/activity')->assertOk();
        $this->assertDescribed($activity, 'get', '/api/v1/activity');
        $this->assertEqualsCanonicalizing($seen, array_column(array_column($activity->json('data'), 'computer'), 'name'));

        foreach (Computer::with('user')->get() as $computer) {
            $visible = in_array($computer->name, $seen, true);
            $address = '/api/v1/computers/'.$computer->id;
            $page = $this->getJson($address.self::days());
            $page->assertStatus($visible ? 200 : 404);
            $this->getJson('/api/v1/activity?computer='.$computer->id)->assertStatus($visible ? 200 : 404);
            if ($visible) {
                $owner = $computer->user->is($viewer) ? null : ['id' => $computer->user->id, 'name' => $computer->user->name];
                $page->assertJsonPath('data.computer.owner', $owner)
                    ->assertJsonPath('data.computer.mayDisconnect', in_array($computer->name, $theirsToDisconnect, true));
                $this->assertSame($owner, $this->getJson('/api/v1/activity?computer='.$computer->id)->json('data.0.computer.owner'));
            }
            // When the owner gets an email is up to the owner.
            $this->patchJson($address, ['silentAfterDays' => 7])->assertStatus($computer->user->is($viewer) ? 204 : 404);

            $answer = $this->deleteJson($address);
            $answer->assertStatus(in_array($computer->name, $theirsToDisconnect, true) ? 204 : ($visible ? 403 : 404));
            $this->assertDescribed($answer, 'delete', '/api/v1/computers/{id}');
            $this->assertSame(in_array($computer->name, $theirsToDisconnect, true), $computer->fresh()->disconnected_at !== null);
        }
    }

    public function test_a_role_that_ends_ends_at_once(): void
    {
        $address = '/api/v1/computers/'.$this->computerOf($this->person)->id.self::days();
        $this->actingAs($this->carer)->getJson($address)->assertOk();

        $this->change($this->manager, $this->carer, looksAfter: [], was: [$this->person])->assertNoContent();

        $this->actingAs($this->carer->fresh())->getJson($address)->assertNotFound();
        $this->getJson('/api/v1/computers')->assertJsonCount(1, 'data');
    }

    public function test_nobody_sees_a_deleted_persons_computers(): void
    {
        $address = '/api/v1/computers/'.$this->computerOf($this->person)->id.self::days();
        $this->actingAs($this->manager)->getJson($address)->assertOk();
        $this->person->delete();
        $this->actingAs($this->manager)->getJson($address)->assertNotFound();
        $this->actingAs($this->carer)->getJson($address)->assertNotFound();
        $this->getJson('/api/v1/people')->assertJsonPath('data.looksAfter', []);
    }

    public function test_a_manager_removes_a_computer_with_its_history(): void
    {
        $computer = $this->computerOf($this->person);
        $address = "/api/v1/computers/$computer->id";
        $this->assertDescribed($this->actingAs($this->manager)->deleteJson("$address/history")->assertConflict(), 'delete', '/api/v1/computers/{id}/history');
        $this->getJson($address.self::days())->assertJsonPath('data.computer.mayRemove', false);
        $computer->disconnect();

        foreach ([$this->person, $this->carer] as $viewer) {
            $this->actingAs($viewer)->getJson($address.self::days())->assertJsonPath('data.computer.mayRemove', false);
            $this->assertDescribed($this->deleteJson("$address/history")->assertForbidden(), 'delete', '/api/v1/computers/{id}/history');
        }
        $this->actingAs($this->other)->deleteJson("$address/history")->assertNotFound();
        $this->assertSame(4, Run::count());

        $this->actingAs($this->manager)->getJson($address.self::days())->assertJsonPath('data.computer.mayRemove', true);
        $this->assertDescribed($this->deleteJson("$address/history")->assertNoContent(), 'delete', '/api/v1/computers/{id}/history');
        $this->assertNull($computer->fresh());
        $this->assertSame(3, Run::count());
        $this->deleteJson("$address/history")->assertNotFound();
        $this->getJson('/api/v1/changes')->assertJsonPath('data.0.what', 'removed')->assertJsonPath('data.0.computer', 'sams-laptop')->assertJsonPath('data.0.person.name', 'Sam Rivera');
    }

    public function test_only_a_manager_removes_what_a_deleted_account_left_behind(): void
    {
        $computer = $this->computerOf($this->person);
        $computer->disconnect();
        $this->person->delete();
        $address = "/api/v1/computers/$computer->id/history";

        $this->actingAs($this->carer)->getJson('/api/v1/people')->assertJsonPath('data.leftBehind', []);
        $this->deleteJson($address)->assertNotFound();

        $people = $this->actingAs($this->manager)->getJson('/api/v1/people')->assertJsonPath('data.leftBehind', [['id' => $computer->id, 'name' => 'sams-laptop', 'lastSeenAt' => null]]);
        $this->assertDescribed($people, 'get', '/api/v1/people');
        $this->deleteJson($address)->assertNoContent();
        $this->getJson('/api/v1/people')->assertJsonPath('data.leftBehind', []);
    }

    public function test_everyone_sees_who_can_see_their_computers(): void
    {
        $answer = $this->actingAs($this->person)->getJson('/api/v1/people')->assertOk()->assertExactJson(['data' => [
            'seenBy' => [
                ['id' => $this->manager->id, 'name' => 'Alex Rivera', 'manager' => true, 'looksAfterYou' => false],
                ['id' => $this->carer->id, 'name' => 'Robin Rivera', 'manager' => false, 'looksAfterYou' => true],
            ],
            'looksAfter' => [],
            'everyone' => null,
            'invitations' => null,
            'leftBehind' => [],
        ]]);
        $this->assertDescribed($answer, 'get', '/api/v1/people');

        $this->actingAs($this->carer)->getJson('/api/v1/people')->assertJsonPath('data.looksAfter', [['id' => $this->person->id, 'name' => 'Sam Rivera']])
            ->assertJsonCount(1, 'data.seenBy')->assertJsonPath('data.everyone', null);
        $this->actingAs($this->other)->getJson('/api/v1/people')->assertJsonPath('data.looksAfter', [])->assertJsonPath('data.everyone', null);
    }

    public function test_a_manager_sees_everyone(): void
    {
        $this->computerOf($this->other)->disconnect();
        $answer = $this->actingAs($this->manager)->getJson('/api/v1/people')->assertOk();
        $this->assertDescribed($answer, 'get', '/api/v1/people');
        $this->assertSame([], $answer->json('data.seenBy'));
        $this->assertSame(['Alex Rivera', 'Kim Example', 'Robin Rivera', 'Sam Rivera'], array_column($answer->json('data.everyone'), 'name'));
        $this->assertSame([1, 0, 1, 1], array_column($answer->json('data.everyone'), 'computers'));
        $this->assertSame([[], [], [$this->person->id], []], array_column($answer->json('data.everyone'), 'looksAfter'));
        $this->assertSame([true, false, false, false], array_column($answer->json('data.everyone'), 'manager'));
    }

    public function test_a_manager_changes_what_someone_can_see(): void
    {
        $answer = $this->change($this->manager, $this->other, looksAfter: [$this->person, $this->carer])->assertNoContent();
        // The test signs in without the cookie that a browser sends.
        app(Request::class)->cookies->set('session', 'x');
        $this->assertRequestDescribed('put', '/api/v1/people/{id}/role');
        $this->assertDescribed($answer, 'put', '/api/v1/people/{id}/role');
        $this->actingAs($this->other)->getJson('/api/v1/computers')->assertJsonCount(3, 'data');

        $this->change($this->manager, $this->other, manager: true, looksAfter: [$this->carer], was: [$this->person, $this->carer])->assertNoContent();
        $this->actingAs($this->other->fresh())->getJson('/api/v1/computers')->assertJsonCount(4, 'data');
        $this->assertSame([$this->carer->id], $this->looksAfter($this->other));

        // Not a manager any more, but still looking after someone.
        $this->change($this->other->fresh(), $this->other, looksAfter: [$this->carer], was: [$this->carer], wasManager: true)->assertNoContent();
        $this->actingAs($this->other->fresh())->getJson('/api/v1/computers')->assertJsonCount(2, 'data');
    }

    public function test_only_a_manager_changes_roles(): void
    {
        foreach ([$this->carer, $this->person, $this->other] as $viewer) {
            $answer = $this->change($viewer, $viewer, manager: true, was: $viewer->is($this->carer) ? [$this->person] : [])->assertForbidden();
            $this->assertDescribed($answer, 'put', '/api/v1/people/{id}/role');
            $this->change($viewer, $this->other, looksAfter: [$this->person])->assertForbidden();
        }
        $this->assertSame([$this->manager->id], User::where('is_manager', true)->pluck('id')->all());
        $this->assertSame(1, DB::table('looks_after')->count());
        $this->assertSame(0, Change::count());
    }

    public function test_someone_who_stops_being_a_manager_meanwhile_changes_nothing(): void
    {
        // The request began while they still were one.
        User::whereKey($this->manager->id)->update(['is_manager' => false]);
        User::whereKey($this->other->id)->update(['is_manager' => true]);
        $this->assertTrue($this->manager->is_manager);

        $this->change($this->manager, $this->person, manager: true)->assertForbidden();
        $this->assertSame([$this->other->id], User::where('is_manager', true)->pluck('id')->all());

        $computer = $this->computerOf($this->person);
        $this->actingAs($this->manager)->deleteJson('/api/v1/computers/'.$computer->id)->assertForbidden();
        $this->assertNull($computer->fresh()->disconnected_at);

        $computer->disconnect();
        $this->deleteJson("/api/v1/computers/$computer->id/history")->assertForbidden();
        $this->assertNotNull($computer->fresh());
    }

    public function test_a_change_whose_answer_was_lost_can_be_sent_again(): void
    {
        foreach ([1, 2] as $time) {
            $this->change($this->manager, $this->other, looksAfter: [$this->person])->assertNoContent();
        }
        $this->assertSame(1, Change::count());

        // That is no way around being a manager.
        $this->change($this->carer, $this->other, looksAfter: [$this->person])->assertForbidden();
    }

    public function test_an_account_that_is_deleted_while_a_page_is_put_together_has_no_name(): void
    {
        $computer = $this->computerOf($this->person);
        $this->person->forceFill(['name' => ''])->save();
        $this->person->delete();

        $this->assertSame(['id' => $this->person->id, 'name' => ''], $computer->ownerFor($this->manager));
        $this->assertIsString($computer->state());
    }

    public function test_there_is_always_a_manager(): void
    {
        $answer = $this->change($this->manager, $this->manager, wasManager: true)->assertUnprocessable();
        $this->assertDescribed($answer, 'put', '/api/v1/people/{id}/role');
        $this->assertTrue($this->manager->fresh()->is_manager);

        $this->change($this->manager, $this->other, manager: true)->assertNoContent();
        $this->change($this->manager, $this->manager, wasManager: true)->assertNoContent();
        $this->assertFalse($this->manager->fresh()->is_manager);
    }

    /** The page was open while someone else changed the same person. */
    public function test_a_change_based_on_something_old_is_refused(): void
    {
        $this->assertDescribed($this->change($this->manager, $this->carer)->assertConflict(), 'put', '/api/v1/people/{id}/role');
        $this->change($this->manager, $this->carer, was: [$this->person], wasManager: true)->assertConflict();
        $this->change($this->manager, $this->carer, was: [$this->person, $this->other])->assertConflict();
        $this->assertSame([$this->person->id], $this->looksAfter($this->carer));
    }

    public function test_what_makes_no_sense_is_refused(): void
    {
        $gone = User::factory()->create();
        $gone->delete();
        $this->change($this->manager, $gone)->assertNotFound();
        foreach ([[$this->other], [$gone]] as $looksAfter) {
            $this->change($this->manager, $this->other, looksAfter: $looksAfter)->assertUnprocessable();
        }

        $good = ['manager' => false, 'looksAfter' => []];
        foreach ([[], ['now' => $good], ['now' => $good, 'before' => ['manager' => false]], ['now' => ['manager' => 'no', 'looksAfter' => []], 'before' => $good],
            ['now' => ['manager' => false, 'looksAfter' => ['1 or 1=1']], 'before' => $good], ['now' => ['manager' => false, 'looksAfter' => 5], 'before' => $good],
            ['now' => [...$good, 'more' => 1], 'before' => $good]] as $body) {
            $this->putJson("/api/v1/people/{$this->other->id}/role", $body)->assertUnprocessable();
        }
        $this->assertSame(1, DB::table('looks_after')->count());
    }

    public function test_someone_can_end_that_another_person_looks_after_them(): void
    {
        $address = "/api/v1/people/{$this->carer->id}/care";
        $this->assertDescribed($this->actingAs($this->other)->deleteJson($address)->assertNotFound(), 'delete', '/api/v1/people/{id}/care');
        $this->assertSame([$this->person->id], $this->looksAfter($this->carer));

        $this->assertDescribed($this->actingAs($this->person)->deleteJson($address)->assertNoContent(), 'delete', '/api/v1/people/{id}/care');
        $this->assertSame([], $this->looksAfter($this->carer));
        $this->deleteJson($address)->assertNotFound();
        // A manager sees everyone.
        $this->deleteJson("/api/v1/people/{$this->manager->id}/care")->assertNotFound();
    }

    public function test_the_log_says_who_changed_what(): void
    {
        $this->travelTo('2026-03-01T12:00:00Z');
        $this->change($this->manager, $this->carer, manager: true, looksAfter: [$this->other], was: [$this->person])->assertNoContent();
        $this->actingAs($this->person)->deleteJson('/api/v1/computers/'.$this->computerOf($this->person)->id)->assertNoContent();
        // Again changes nothing, and says nothing.
        $this->deleteJson('/api/v1/computers/'.$this->computerOf($this->person)->id)->assertNoContent();

        $answer = $this->actingAs($this->manager)->getJson('/api/v1/changes')->assertOk()->assertJsonPath('next', null);
        $this->assertDescribed($answer, 'get', '/api/v1/changes');
        [$alex, $robin, $sam, $kim] = [
            ['id' => $this->manager->id, 'name' => 'Alex Rivera', 'you' => true], ['id' => $this->carer->id, 'name' => 'Robin Rivera', 'you' => false],
            ['id' => $this->person->id, 'name' => 'Sam Rivera', 'you' => false], ['id' => $this->other->id, 'name' => 'Kim Example', 'you' => false],
        ];
        $this->assertSame([
            ['disconnected', $sam, $sam, null, 'sams-laptop'], ['not_looked_after', $alex, $sam, $robin, null],
            ['looked_after', $alex, $kim, $robin, null], ['manager', $alex, $robin, null, null],
        ], array_map(fn (array $change) => [$change['what'], $change['madeBy'], $change['person'], $change['carer'], $change['computer']], $answer->json('data')));
        $this->assertSame('2026-03-01T12:00:00Z', $answer->json('data.0.madeAt'));
    }

    public function test_the_log_shows_others_only_what_concerns_them(): void
    {
        $this->change($this->manager, $this->manager, manager: true, looksAfter: [$this->other], wasManager: true)->assertNoContent();
        $this->change($this->manager, $this->carer, looksAfter: [], was: [$this->person])->assertNoContent();

        $whats = fn (User $viewer) => array_column($this->actingAs($viewer)->getJson('/api/v1/changes')->json('data'), 'what');
        $this->assertSame(['not_looked_after', 'looked_after'], $whats($this->manager));
        $this->assertSame(['looked_after'], $whats($this->other));
        $this->assertSame(['not_looked_after'], $whats($this->person));
        $this->assertSame(['not_looked_after'], $whats($this->carer));
        $this->assertSame([], $whats(User::factory()->create()));
    }

    public function test_the_log_comes_page_by_page_and_survives_a_deleted_person(): void
    {
        foreach (range(1, 51) as $number) {
            Change::note(Change::CONNECTED, $this->other, $this->other, computer: "computer-$number");
        }
        $this->other->forceFill(['name' => ''])->save();
        $this->other->delete();

        $first = $this->actingAs($this->manager)->getJson('/api/v1/changes')->assertOk()->assertJsonCount(50, 'data');
        $this->assertDescribed($first, 'get', '/api/v1/changes');
        $this->assertSame(['id' => $this->other->id, 'name' => '', 'you' => false], $first->json('data.0.madeBy'));
        $this->getJson('/api/v1/changes?before='.$first->json('next'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.computer', 'computer-1')->assertJsonPath('next', null);
        $this->getJson('/api/v1/changes?before=x')->assertUnprocessable();
    }

    public function test_the_first_manager_is_chosen_on_the_server(): void
    {
        User::query()->update(['is_manager' => false]);
        $this->artisan('people:manager')->expectsOutput('There is no manager yet.')->assertSuccessful();
        $this->artisan('people:manager', ['email' => 'nobody@example.com'])->assertFailed();

        $this->artisan('people:manager', ['email' => strtoupper($this->carer->email)])->assertSuccessful();
        $this->assertTrue($this->carer->fresh()->is_manager);
        $this->assertSame([$this->person->id], $this->looksAfter($this->carer));
        Artisan::call('people:manager');
        $this->assertStringContainsString($this->carer->email, Artisan::output());
        $this->actingAs($this->carer->fresh())->getJson('/api/v1/changes')->assertJsonPath('data.0.what', 'manager')->assertJsonPath('data.0.madeBy', null);

        // Once more changes nothing.
        $this->artisan('people:manager', ['email' => $this->carer->email])->assertSuccessful();
        $this->assertSame(1, Change::count());
    }

    private static function days(): string
    {
        return '?dayStarts='.implode(',', array_map(fn (int $day): int => now()->startOfDay()->subDays(13 - $day)->getTimestamp(), range(0, 13)));
    }

    /**
     * @param  list<User>  $looksAfter
     * @param  list<User>  $was
     */
    private function change(User $by, User $whom, bool $manager = false, array $looksAfter = [], bool $wasManager = false, array $was = []): TestResponse
    {
        $ids = fn (array $people): array => array_map(fn (User $person): int => $person->id, $people);

        return $this->actingAs($by)->putJson("/api/v1/people/$whom->id/role", [
            'now' => ['manager' => $manager, 'looksAfter' => $ids($looksAfter)], 'before' => ['manager' => $wasManager, 'looksAfter' => $ids($was)],
        ]);
    }

    /** @return list<int> */
    private function looksAfter(User $carer): array
    {
        return DB::table('looks_after')->where('carer_id', $carer->id)->pluck('person_id')->all();
    }

    private function computerOf(User $owner): Computer
    {
        return Computer::whereBelongsTo($owner)->sole();
    }
}
