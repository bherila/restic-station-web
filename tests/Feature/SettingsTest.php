<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\Computer;
use App\Models\SettingsChange;
use App\Models\User;
use App\People\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ChecksDescription;
use Tests\TestCase;

/** Someone asks for other settings here, and the computer fetches that and says what it did. */
final class SettingsTest extends TestCase
{
    use ChecksDescription, RefreshDatabase;

    private const string KEY = 'rsc_ccccccccccccccccccccccccccccccccccccccccccc';

    private const string SET = '6F9619FF-8B86-D011-B42D-00C04FC964FF';

    private const string WANTED = '/api/computer/v1/settings-changes';

    private const array KEEP = ['last' => null, 'hourly' => null, 'daily' => 7, 'weekly' => 4, 'monthly' => 12, 'yearly' => null];

    private const array SETTINGS = ['folders' => ['/home/sam/Documents', '/home/sam/ Odd '], 'keep' => self::KEEP, 'changeable' => ['name', 'folders', 'schedule', 'keep', 'something_newer']];

    private User $sam;

    private User $alex;

    private Computer $computer;

    private string $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-15T12:00:00Z');
        $this->version = str_repeat('a', 64);
        $this->sam = User::factory()->create(['name' => 'Sam Rivera']);
        $this->alex = User::factory()->create(['name' => 'Alex Rivera']);
        DB::table('looks_after')->insert(['carer_id' => $this->alex->id, 'person_id' => $this->sam->id]);
        $this->computer = Computer::factory()->for($this->sam)->create(['name' => 'sams-laptop', 'key_hash' => hash('sha256', self::KEY)]);
        $this->checkIn();
    }

    public function test_the_page_shows_what_the_computer_says_about_its_settings(): void
    {
        $this->assertRequestDescribed('post', '/api/computer/v1/check-ins');
        $details = $this->details();
        $this->assertDescribed($details, 'get', '/api/v1/computers/{id}');
        $details->assertJsonPath('data.remoteChanges', true);
        // A folder's name can end with a space, and the computer may allow what this version doesn't know.
        $this->assertSame(['version' => $this->version, ...self::SETTINGS, 'changeable' => ['name', 'folders', 'schedule', 'keep']], $details->json('data.sets.0.settings'));
        $this->assertNull($details->json('data.sets.0.change'));
    }

    public function test_an_older_computer_says_nothing_about_changes(): void
    {
        $this->checkIn(['remoteChanges' => null], settings: null);

        $this->details()->assertJsonPath('data.remoteChanges', null)->assertJsonPath('data.sets.0.settings', null);
        $this->ask(['name' => 'Papers'])->assertConflict();
    }

    public function test_someone_asks_and_the_computer_applies_it(): void
    {
        $wanted = ['name' => 'Papers', 'folders' => ['/home/sam/Documents', '/home/sam/Letters '], 'schedule' => ['kind' => 'daily', 'hour' => 20, 'minute' => 30]];
        $this->assertDescribed($this->ask($wanted + ['keep' => self::KEEP])->assertNoContent(), 'put', '/api/v1/computers/{id}/sets/{set}/change');
        app(Request::class)->cookies->set('session', 'x');
        $this->assertRequestDescribed('put', '/api/v1/computers/{id}/sets/{set}/change');
        $asked = $this->details();
        $this->assertDescribed($asked, 'get', '/api/v1/computers/{id}');
        $asked->assertJsonPath('data.sets.0.change', ['id' => SettingsChange::sole()->id, 'status' => 'open', 'reason' => null, 'askedAt' => '2026-03-15T12:00:00Z', 'askedBy' => ['name' => 'Alex Rivera', 'you' => false],
            'answeredAt' => null, 'name' => 'Papers', 'folders' => $wanted['folders'], 'schedule' => ['kind' => 'daily', 'minutes' => null, 'minute' => 30, 'hour' => 20, 'weekday' => null], 'keep' => null]);

        // Without what stays as it is.
        $answer = $this->wanted();
        $this->assertDescribed($answer, 'get', self::WANTED);
        $id = SettingsChange::sole()->id;
        $answer->assertExactJson(['data' => [['id' => $id, 'setId' => strtolower(self::SET), 'basedOn' => $this->version, 'askedAt' => '2026-03-15T12:00:00Z', 'askedBy' => 'Alex Rivera'] + $wanted]]);

        $this->travel(5)->minutes();
        $this->assertDescribed($this->answer($id, 'waiting')->assertNoContent(), 'post', self::WANTED.'/{id}/answer');
        $this->assertRequestDescribed('post', self::WANTED.'/{id}/answer');
        $this->wanted()->assertJsonCount(1, 'data')->assertJsonPath('data.0.askedAt', '2026-03-15T12:00:00Z');
        $this->details()->assertJsonPath('data.sets.0.change.status', 'waiting')->assertJsonPath('data.sets.0.change.askedAt', '2026-03-15T12:00:00Z');

        foreach ([1, 2] as $time) {
            $this->answer($id, 'applied')->assertNoContent();
        }
        $this->answer($id, 'waiting')->assertNoContent();
        $this->wanted()->assertExactJson(['data' => []]);
        $this->details()->assertJsonPath('data.sets.0.change.status', 'applied')->assertJsonPath('data.sets.0.change.answeredAt', '2026-03-15T12:05:00Z');
        $this->assertSame([['settings_asked', $this->alex->id], ['settings_applied', null]], Change::orderBy('id')->get()->map(fn (Change $change): array => [$change->what, $change->made_by])->all());
        $this->assertDescribed($this->withoutToken()->actingAs($this->sam)->getJson('/api/v1/changes')->assertJsonPath('data.0.computer', 'sams-laptop'), 'get', '/api/v1/changes');
    }

    public function test_a_refusal_says_why(): void
    {
        $this->ask(['name' => 'Papers']);
        $this->answer(SettingsChange::sole()->id, 'refused', 'said_no')->assertNoContent();

        $this->details()->assertJsonPath('data.sets.0.change.status', 'refused')->assertJsonPath('data.sets.0.change.reason', 'said_no');
        $this->wanted()->assertExactJson(['data' => []]);
        $this->assertSame('settings_refused', Change::latest('id')->value('what'));
    }

    public function test_a_later_change_replaces_the_one_before(): void
    {
        $this->ask(['name' => 'Papers']);
        $this->ask(['name' => 'Letters'])->assertNoContent();
        [$first, $second] = SettingsChange::orderBy('id')->pluck('id')->all();

        $this->wanted()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Letters');
        // The computer had already fetched the first one.
        $this->answer($first, 'refused', 'said_no')->assertNoContent();
        $this->details()->assertJsonPath('data.sets.0.change.name', 'Letters')->assertJsonPath('data.sets.0.change.status', 'open');
        $this->answer($first, 'applied')->assertNoContent();
        $this->wanted()->assertJsonPath('data.0.id', $second);

        // Taking back the last one doesn't bring an earlier one back.
        $this->ask(['name' => 'Bills'])->assertNoContent();
        // Not one that they saw before, when someone has asked for something else since.
        $this->actingAs($this->sam)->deleteJson($this->address().'/'.$second)->assertConflict();
        $this->wanted()->assertJsonPath('data.0.name', 'Bills');
        $last = SettingsChange::max('id');
        $this->actingAs($this->sam)->deleteJson($this->address().'/'.$last)->assertNoContent();
        $this->assertSame(['settings_withdrawn', $this->sam->id], [Change::latest('id')->first()->what, Change::latest('id')->first()->made_by]);
        $this->wanted()->assertExactJson(['data' => []]);
        $this->deleteJson($this->address().'/'.$last)->assertConflict();
    }

    public function test_a_change_can_be_taken_back_until_the_computer_answers(): void
    {
        $address = $this->address();
        $this->ask(['name' => 'Papers']);
        $this->assertDescribed($this->actingAs($this->sam)->deleteJson($address.'/'.SettingsChange::sole()->id)->assertNoContent(), 'delete', '/api/v1/computers/{id}/sets/{set}/change/{change}');
        $this->wanted()->assertExactJson(['data' => []]);
        $this->details()->assertJsonPath('data.sets.0.change', null);
        $this->assertDescribed($this->deleteJson($address.'/'.SettingsChange::sole()->id)->assertConflict(), 'delete', '/api/v1/computers/{id}/sets/{set}/change/{change}');

        // A refusal is no news any more.
        $id = SettingsChange::sole()->id;
        $this->answer($id, 'refused', 'said_no')->assertNoContent();
        $this->details()->assertJsonPath('data.sets.0.change', null);
        // It was just being applied, and then that is what happened.
        $this->answer($id, 'applied')->assertNoContent();
        $this->details()->assertJsonPath('data.sets.0.change.status', 'applied');
    }

    public function test_who_can_no_longer_see_the_computer_has_no_say(): void
    {
        $this->ask(['name' => 'Papers']);
        DB::table('looks_after')->delete();

        $this->wanted()->assertExactJson(['data' => []]);
        $this->details()->assertJsonPath('data.sets.0.change', null);
        $this->ask(['name' => 'Letters'])->assertNotFound();
        $this->actingAs($this->alex)->deleteJson($this->address().'/'.SettingsChange::sole()->id)->assertNotFound();

        $this->ask(['name' => 'Papers'], $this->sam)->assertNoContent();
        $this->wanted()->assertJsonCount(1, 'data');
        $manager = User::factory()->create(['is_manager' => true]);
        $this->ask(['name' => 'Papers'], $manager)->assertNoContent();
        $manager->delete();
        $this->wanted()->assertExactJson(['data' => []]);
    }

    public function test_a_change_does_not_come_back_with_a_role(): void
    {
        $manager = User::factory()->create(['is_manager' => true]);
        User::factory()->create(['is_manager' => true]);
        $roles = app(Roles::class);

        $this->ask(['name' => 'Papers']);
        $roles->stop($this->sam, $this->alex->id);
        $roles->change($manager, $this->alex->id, false, [$this->sam->id]);
        $this->wanted()->assertExactJson(['data' => []]);

        $this->ask(['name' => 'Papers'])->assertNoContent();
        $roles->change($manager, $this->alex->id, false, []);
        $roles->change($manager, $this->alex->id, false, [$this->sam->id]);
        $this->wanted()->assertExactJson(['data' => []]);

        $this->ask(['name' => 'Papers'], $manager)->assertNoContent();
        $roles->change($manager, $manager->id, false, []);
        $roles->change(null, $manager->id, true, []);
        $this->wanted()->assertExactJson(['data' => []]);

        // It stays while they may still see the computer.
        $this->ask(['name' => 'Papers'])->assertNoContent();
        $roles->change($manager, $this->alex->id, true, []);
        $this->wanted()->assertJsonCount(1, 'data');
    }

    public function test_a_computer_only_gets_and_answers_its_own(): void
    {
        $this->ask(['name' => 'Papers']);
        $key = 'rsc_'.str_repeat('d', 43);
        Computer::factory()->for($this->sam)->create(['key_hash' => hash('sha256', $key)]);

        $this->withToken($key)->getJson(self::WANTED)->assertExactJson(['data' => []]);
        $this->withToken($key)->postJson(self::WANTED.'/'.SettingsChange::sole()->id.'/answer', ['answer' => 'applied'])->assertNotFound();
        $this->withToken('rsc_'.str_repeat('e', 43))->getJson(self::WANTED)->assertUnauthorized();
        $this->assertSame('open', SettingsChange::sole()->status);
    }

    public function test_a_computer_that_stops_taking_changes_gives_them_up(): void
    {
        $this->ask(['name' => 'Papers']);
        $this->checkIn(['remoteChanges' => false], settings: null);

        $this->wanted()->assertExactJson(['data' => []]);
        $this->details()->assertJsonPath('data.remoteChanges', false)->assertJsonPath('data.sets.0.change.status', 'refused')->assertJsonPath('data.sets.0.change.reason', 'turned_off');
        $this->assertDescribed($this->ask(['name' => 'Letters'])->assertConflict(), 'put', '/api/v1/computers/{id}/sets/{set}/change');
        $this->assertSame('settings_refused', Change::latest('id')->value('what'));
        $lines = Change::count();
        // Such as an odd computer, which still sends them.
        $this->checkIn(['remoteChanges' => false]);
        $this->assertSame($lines, Change::count());
        $this->details()->assertJsonPath('data.sets.0.settings', null);
        $this->ask(['name' => 'Letters'])->assertConflict();
    }

    /** @return array<string, array{bool}> */
    public static function ends(): array
    {
        return ['turned off, with a configuration it can’t read' => [false], 'disconnected' => [true]];
    }

    #[DataProvider('ends')]
    public function test_the_names_of_folders_go_with_the_permission(bool $disconnected): void
    {
        $this->ask(['folders' => ['/home/sam/Secret'], 'name' => 'Papers']);
        $this->answer(SettingsChange::sole()->id, 'refused', 'said_no');
        $this->ask(['folders' => ['/home/sam/Secret']]);
        $this->answer(SettingsChange::max('id'), 'waiting');
        $this->travel(1)->hours();
        $disconnected ? $this->actingAs($this->sam)->deleteJson('/api/v1/computers/'.$this->computer->id)->assertNoContent() : $this->checkIn(['remoteChanges' => false, 'sets' => null]);

        $this->assertStringNotContainsString('sam/', json_encode([DB::table('computers')->get(), DB::table('settings_changes')->get()], JSON_UNESCAPED_SLASHES));
        $this->details()->assertJsonPath('data.sets.0.settings', null)->assertJsonPath('data.sets.0.change.status', 'refused')
            ->assertJsonPath('data.sets.0.change.reason', 'turned_off')->assertJsonPath('data.computer.sets.0.name', 'Documents');
        $this->assertSame('said_no', SettingsChange::orderBy('id')->value('reason'));
        $this->assertSame($disconnected ? 'disconnected' : 'settings_refused', Change::latest('id')->value('what'));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function halfSettings(): array
    {
        return ['no rule' => [['keep' => []]], 'half a rule' => [['keep' => ['daily' => 1]]], 'an unknown rule' => [['keep' => ['forever' => 1]]], 'a list' => [['keep' => [1, 2, 3, 4, 5, 6]]]];
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('halfSettings')]
    public function test_a_report_that_no_page_could_show_is_not_taken(array $settings): void
    {
        $this->report(settings: $settings)->assertUnprocessable();
        $this->report(['sets' => [['settings' => []] + $this->set(null)]])->assertUnprocessable();
        $this->details()->assertJsonPath('data.sets.0.settings.keep', self::KEEP);
    }

    public function test_a_set_without_folders_is_reported_too(): void
    {
        $this->checkIn(settings: ['folders' => [], 'changeable' => []]);
        $this->details()->assertJsonPath('data.sets.0.settings.folders', [])->assertJsonPath('data.sets.0.settings.changeable', []);
    }

    public function test_only_what_the_computer_has_now_can_be_changed(): void
    {
        $this->ask(['name' => 'Papers'], basedOn: str_repeat('b', 64))->assertConflict();
        $this->ask(['name' => 'Documents'])->assertUnprocessable();
        $this->ask([])->assertUnprocessable();
        $this->actingAs($this->alex)->putJson(str_replace(self::SET, fake()->uuid(), $this->address()), ['basedOn' => $this->version, 'name' => 'Papers'])->assertNotFound();
        $this->checkIn(settings: ['changeable' => ['schedule']]);
        $this->ask(['name' => 'Papers'])->assertConflict();
        $this->ask(['schedule' => ['kind' => 'hourly', 'minute' => 5], 'name' => 'Documents'])->assertNoContent();
        $this->assertSame(['schedule' => ['kind' => 'hourly', 'minute' => 5]], SettingsChange::sole()->wanted);

        $this->computer->refresh()->disconnect();
        $this->ask(['schedule' => ['kind' => 'hourly', 'minute' => 6]])->assertConflict();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function nonsense(): array
    {
        return [
            'no name' => [['name' => ' ']],
            'a name in two lines' => [['name' => "Pa\npers"]],
            'no folder' => [['folders' => []]],
            'half a path' => [['folders' => ['Documents']]],
            'a way around' => [['folders' => ['/home/sam/../alex']]],
            'a folder in two lines' => [['folders' => ["/home\n/sam"]]],
            'the same folder twice' => [['folders' => ['/home', '/home']]],
            'too many folders' => [['folders' => array_map(fn (int $number): string => "/$number", range(1, 101))]],
            'an empty schedule' => [['schedule' => []]],
            'the same folders in another order' => [['folders' => array_reverse(self::SETTINGS['folders'])]],
            'an unknown schedule' => [['schedule' => ['kind' => 'yearly']]],
            'a schedule without its time' => [['schedule' => ['kind' => 'daily', 'hour' => 3]]],
            'an hour that does not exist' => [['schedule' => ['kind' => 'daily', 'hour' => 24, 'minute' => 0]]],
            'all the time' => [['schedule' => ['kind' => 'everyMinutes', 'minutes' => 1]]],
            'keeping none' => [['keep' => ['daily' => 0] + self::KEEP]],
            'half a rule' => [['keep' => ['daily' => 7]]],
            'a rule of its own' => [['keep' => ['forever' => 7] + self::KEEP]],
        ];
    }

    /** @param  array<string, mixed>  $wanted */
    #[DataProvider('nonsense')]
    public function test_nonsense_is_not_passed_on(array $wanted): void
    {
        $this->assertDescribed($this->ask($wanted)->assertUnprocessable(), 'put', '/api/v1/computers/{id}/sets/{set}/change');
        $this->assertSame(0, SettingsChange::count());
    }

    public function test_nothing_else_can_be_asked_for(): void
    {
        $this->ask(['name' => 'Papers', 'excludes' => ['*'], 'commands' => ['rm'], 'destinations' => []])->assertNoContent();

        $this->assertSame(['name' => 'Papers'], SettingsChange::sole()->wanted);
    }

    public function test_a_change_is_forgotten_after_three_months(): void
    {
        $this->ask(['name' => 'Papers']);
        $this->travel(89)->days();
        $this->artisan('model:prune', ['--model' => [SettingsChange::class]]);
        $this->assertSame(1, SettingsChange::count());
        $this->travel(2)->days();
        $this->artisan('model:prune', ['--model' => [SettingsChange::class]]);
        $this->assertSame(0, SettingsChange::count());
    }

    private function address(): string
    {
        return '/api/v1/computers/'.$this->computer->id.'/sets/'.self::SET.'/change';
    }

    /** @param  array<string, mixed>  $wanted */
    private function ask(array $wanted, ?User $by = null, ?string $basedOn = null): TestResponse
    {
        return $this->withoutToken()->actingAs($by ?? $this->alex)->putJson($this->address(), ['basedOn' => $basedOn ?? $this->version] + $wanted);
    }

    private function wanted(): TestResponse
    {
        return $this->withToken(self::KEY)->getJson(self::WANTED)->assertOk();
    }

    private function answer(int $id, string $answer, ?string $reason = null): TestResponse
    {
        return $this->withToken(self::KEY)->postJson(self::WANTED."/$id/answer", ['answer' => $answer] + ($reason === null ? [] : ['reason' => $reason]));
    }

    private function details(): TestResponse
    {
        $starts = array_map(fn (int $ago): int => now()->startOfDay()->subDays($ago)->getTimestamp(), range(13, 0));

        return $this->withoutToken()->actingAs($this->sam)->getJson('/api/v1/computers/'.$this->computer->id.'?dayStarts='.implode(',', $starts))->assertOk();
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  ?array<string, mixed>  $settings
     */
    private function checkIn(array $changes = [], ?array $settings = []): void
    {
        $this->report($changes, $settings)->assertNoContent();
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  ?array<string, mixed>  $settings
     */
    private function report(array $changes = [], ?array $settings = []): TestResponse
    {
        return $this->withToken(self::KEY)->postJson('/api/computer/v1/check-ins', array_filter($changes + ['remoteChanges' => true], fn (mixed $value, string $what): bool => $value !== null || $what === 'sets', ARRAY_FILTER_USE_BOTH) + [
            'sentAt' => now()->toIso8601ZuluString(), 'nextContactInSeconds' => 3600, 'name' => 'sams-laptop', 'platform' => 'linux', 'version' => '0.2.0',
            'needsAttention' => false, 'runs' => [],
            'sets' => [$this->set($settings)],
        ]);
    }

    /**
     * @param  ?array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function set(?array $settings): array
    {
        return ['id' => self::SET, 'name' => 'Documents', 'schedule' => ['kind' => 'daily', 'hour' => 1, 'minute' => 0], 'needsAttention' => false, 'running' => false,
            'destinations' => []] + ($settings === null ? [] : ['settings' => $settings + ['version' => $this->version] + self::SETTINGS]);
    }
}
