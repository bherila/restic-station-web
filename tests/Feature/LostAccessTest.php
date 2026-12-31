<?php

namespace Tests\Feature;

use App\Alerts\Email;
use App\Computers\Settings;
use App\Mail\AlertsMail;
use App\Models\Alert;
use App\Models\Change;
use App\Models\Computer;
use App\Models\ConnectionRequest;
use App\Models\Run;
use App\Models\SettingsChange;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** What stops when auth-manager deletes someone's account, and what waits when it only takes their access away. */
final class LostAccessTest extends TestCase
{
    use RefreshDatabase;

    private const string KEY = 'rsc_ddddddddddddddddddddddddddddddddddddddddddd';

    private const string TOMBSTONE = '648b1f85-9192-4eb2-943d-734c5f5fd817';

    private User $person;

    private Computer $computer;

    /** @var list<string> Subjects that auth-manager deleted, until this app says that it knows. */
    private array $deleted = [];

    /** What auth-manager says about anyone's access; null when it is down. */
    private ?bool $active = true;

    /** @var list<string> */
    private array $asked = [];

    /** @var array<string, mixed> Who signs in. */
    private array $identity = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $this->person = $this->someone('subject-1', 'sam@example.com');
        $this->computer = Computer::factory()->for($this->person)->create(['key_hash' => hash('sha256', self::KEY)]);
        DB::table('alert_watch')->update(['silence_counts_from' => '2026-01-01 00:00:00', 'looked_at' => now()]);

        Http::preventStrayRequests();
        Http::fake([
            'auth.example.com/oauth/token' => Http::response(['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 60]),
            'auth.example.com/api/oauth/user' => fn () => Http::response($this->identity),
            'auth.example.com/api/reconciliation/identity-status' => function (Request $request) {
                $this->asked[] = $request['subject'];

                return $this->active === null ? Http::response('', 503) : Http::response(['contract_version' => 1, 'active' => $this->active]
                    + ($this->active ? ['subject' => $request['subject'], 'credential_version' => 1] : []));
            },
            'auth.example.com/api/reconciliation/identity-tombstones/*' => function () {
                array_shift($this->deleted);

                return Http::response(['contract_version' => 1, 'acknowledgement' => ['tombstone_id' => self::TOMBSTONE, 'acknowledged_at' => now()->toIso8601ZuluString('microsecond')]]);
            },
            'auth.example.com/api/reconciliation/identity-tombstones?*' => fn () => Http::response([
                'contract_version' => 1, 'has_more' => false, 'next_cursor' => null, 'data' => array_map(fn (string $subject): array => [
                    'id' => self::TOMBSTONE, 'subject' => $subject, 'tombstoned_at' => now()->toIso8601ZuluString('microsecond'),
                    'purge_after' => now()->addDays(30)->toIso8601ZuluString('microsecond'), 'provider_purged_at' => null,
                ], $this->deleted),
            ]),
        ]);
    }

    public function test_what_someone_asked_of_a_computer_waits_without_access_and_ends_with_the_account(): void
    {
        config(['bherila-auth.provider_identity.enabled' => true]);
        $other = Computer::factory()->for($this->someone('subject-2', 'alex@example.com'))->create(['key_hash' => hash('sha256', $key = 'rsc_'.str_repeat('e', 43))]);
        $this->person->forceFill(['is_manager' => true])->save();
        DB::transaction(fn () => Settings::ask($this->person, $other, fake()->uuid(), str_repeat('a', 64), ['name' => 'Papers']));
        $asked = fn (): int => count($this->withToken($key)->getJson('/api/computer/v1/settings-changes')->assertOk()->json('data'));
        $this->assertSame(1, $asked());

        $this->active = false;
        $this->assertSame(0, $asked());
        // Nor while nobody knows. It costs little to wait.
        $this->active = null;
        $this->assertSame(0, $asked());
        $this->active = true;
        DB::transaction(fn () => Settings::ask($this->person, $other, fake()->uuid(), str_repeat('a', 64), ['name' => 'Letters']));
        $this->asked = [];
        $this->assertSame(2, $asked());
        $this->assertSame(['subject-1'], $this->asked, 'Asked once for each person.');

        $this->learn('subject-1')->assertSuccessful();
        $this->assertSame(0, $asked());
        $this->assertSame(['withdrawn'], SettingsChange::distinct()->pluck('status')->all());
    }

    public function test_a_deleted_account_ends_everything_but_the_history(): void
    {
        $this->problem();
        ConnectionRequest::create(['key_hash' => str_repeat('a', 64), 'code_hash' => str_repeat('b', 64), 'name' => 'new-laptop',
            'platform' => 'macos', 'version' => '0.1.6', 'user_id' => $this->person->id, 'expires_at' => now()->addMinutes(15)]);
        $other = Computer::factory()->for($this->someone('Subject-1', 'alex@example.com'))->create();
        Alert::create(['computer_id' => $other->id, 'kind' => Alert::SILENT, 'mailed_at' => now()]);

        // The same subject at another auth-manager, from before this app moved.
        $elsewhere = $this->someone('subject-1', 'kim@example.com', 'elsewhere');
        DB::table('sessions')->insert([
            ['id' => 'theirs', 'user_id' => $this->person->id, 'ip_address' => '192.0.2.1', 'payload' => '', 'last_activity' => 0],
            ['id' => 'not-theirs', 'user_id' => $elsewhere->id, 'ip_address' => '192.0.2.1', 'payload' => '', 'last_activity' => 0],
        ]);

        // One that was disconnected before doesn't keep the next one connected.
        Computer::factory()->for($this->person)->create(['disconnected_at' => now()->subYear(), 'key_hash' => null]);
        $next = Computer::factory()->for($this->person)->create();

        $this->person->forceFill(['is_manager' => true])->save();
        DB::table('looks_after')->insert([['carer_id' => $this->person->id, 'person_id' => $elsewhere->id], ['carer_id' => $elsewhere->id, 'person_id' => $this->person->id],
            ['carer_id' => $elsewhere->id, 'person_id' => $other->user_id]]);

        $this->learn('subject-1')->assertSuccessful();

        $this->assertSame([], $this->deleted, 'auth-manager was told.');
        $this->assertNotNull($elsewhere->fresh());
        $this->assertSame(['not-theirs'], DB::table('sessions')->pluck('id')->all());
        $account = User::withTrashed()->find($this->person->id);
        $this->assertTrue($account->trashed());
        $this->assertFalse($account->is_manager);
        $this->assertSame([$other->user_id], DB::table('looks_after')->pluck('person_id')->all());
        $this->assertStringNotContainsString('sam', strtolower(json_encode($account->getAttributes())));
        $this->assertNotNull($this->computer->refresh()->disconnected_at);
        $this->assertNotNull($next->refresh()->disconnected_at);
        $this->assertSame([[Change::CLOSED, $this->person->id, null]], Change::where('what', '!=', Change::JOINED)->get()->map(fn (Change $change) => [$change->what, $change->person_id, $change->made_by])->all());
        $this->assertSame(2, $this->computer->runs()->count());
        $this->assertDatabaseCount('connection_requests', 0);
        // A computer that hears this stops reporting. Its backups go on.
        $this->withToken(self::KEY)->postJson('/api/computer/v1/check-ins', [])->assertUnauthorized()->assertJsonPath('code', 'not_connected');
        $this->artisan('alerts:send')->assertSuccessful();
        Mail::assertNothingSent();

        // A subject is not the same as another one that differs only in case.
        $this->assertNull($other->refresh()->disconnected_at);
        $this->assertDatabaseCount('alerts', 1);

        // It can be said twice, and about someone who was never here.
        $this->learn('subject-1')->assertSuccessful();
        $this->learn('subject-9')->assertSuccessful();
        $this->assertSame([], $this->deleted);
        $this->assertSame(2, User::count());
    }

    public function test_a_deleted_person_is_signed_out_whatever_the_settings_say(): void
    {
        $this->signInAs('subject-1', 'sam@example.com')->assertRedirect('/');
        $this->getJson('/api/v1/me')->assertOk();

        $this->learn('subject-1')->assertSuccessful();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertSame([], $this->asked, 'Nothing here needed the setting for that.');
    }

    public function test_a_deleted_account_does_not_come_back_but_its_address_can(): void
    {
        $this->learn('subject-1')->assertSuccessful();

        // For example a sign-in that began before the account was deleted.
        $this->signInAs('subject-1', 'sam@example.com')->assertConflict();
        $this->assertGuest();

        $this->signInAs('subject-2', 'sam@example.com')->assertRedirect('/');
        $this->getJson('/api/v1/computers')->assertOk()->assertJsonPath('data', []);
        $this->getJson("/api/v1/computers/{$this->computer->id}")->assertNotFound();
    }

    public function test_a_computer_cannot_say_yes_to_an_account_that_was_just_deleted(): void
    {
        $key = 'rsc_eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
        $this->learn('subject-1')->assertSuccessful();
        // Typed in while the account was being closed.
        ConnectionRequest::create(['key_hash' => hash('sha256', $key), 'code_hash' => str_repeat('b', 64), 'name' => 'new-laptop',
            'platform' => 'macos', 'version' => '0.1.6', 'user_id' => $this->person->id, 'expires_at' => now()->addMinutes(15)]);

        $this->withToken($key)->postJson('/api/computer/v1/connection/confirm')->assertUnauthorized()->assertJsonPath('code', 'not_connected');
        $this->assertDatabaseCount('computers', 1);
    }

    public function test_emails_wait_while_someone_has_no_access(): void
    {
        config(['bherila-auth.provider_identity.enabled' => true]);
        $this->problem();
        $this->person->forceFill(['alert_email_failing_since' => now()->subDay()])->save();

        $this->active = false;
        $this->artisan('alerts:send')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertSame(['subject-1'], $this->asked);
        $this->get('/health')->assertOk();
        $this->assertNull($this->computer->refresh()->disconnected_at);

        $this->active = true;
        $this->artisan('alerts:send')->assertSuccessful();
        Mail::assertSent(AlertsMail::class, 1);
    }

    public function test_only_the_provider_that_someone_comes_from_is_asked_about_them(): void
    {
        config(['bherila-auth.provider_identity.enabled' => true]);
        $this->problem(Computer::factory()->for($this->someone('subject-2', 'alex@example.com', 'elsewhere'))->create());
        $this->active = false;

        $this->artisan('alerts:send')->assertSuccessful();

        Mail::assertSent(AlertsMail::class, 1);
        $this->assertSame([], $this->asked);
    }

    public function test_a_computer_that_goes_while_its_email_is_written_is_no_problem(): void
    {
        $this->problem();
        $this->problem($other = Computer::factory()->for($this->person)->create(['name' => 'other-laptop']));
        $this->artisan('alerts:send')->assertSuccessful();
        Alert::query()->update(['mailed_at' => null]);
        $gone = false;
        DB::listen(function (QueryExecuted $query) use (&$gone): void {
            // For example because it was connected again, and goes on as a new one.
            if (! $gone && preg_match('/^select \\* from .alerts/', $query->sql)) {
                $gone = true;
                $this->computer->delete();
            }
        });

        $this->assertTrue((new Email)->tell($this->person));

        $this->assertTrue($gone);
        Mail::assertSent(AlertsMail::class, 2);
        $this->assertStringContainsString('other-laptop', Mail::sent(AlertsMail::class)->last()->render());
        $this->assertNull($this->person->refresh()->alert_email_failing_since);
    }

    public function test_emails_go_out_while_auth_manager_cannot_be_asked(): void
    {
        config(['bherila-auth.provider_identity.enabled' => true]);
        $this->problem();
        $this->problem(Computer::factory()->for($this->someone('subject-2', 'alex@example.com'))->create());

        $this->active = null;
        $this->artisan('alerts:send')->assertSuccessful();

        Mail::assertSent(AlertsMail::class, 2);
        $this->assertSame(['subject-1'], array_values(array_unique($this->asked)), 'One try is enough to know.');
    }

    public function test_access_is_not_checked_for_emails_unless_the_setting_is_on(): void
    {
        $this->problem();
        $this->active = false;

        $this->artisan('alerts:send')->assertSuccessful();

        Mail::assertSent(AlertsMail::class, 1);
        $this->assertSame([], $this->asked);
    }

    public function test_the_scheduler_asks_for_deleted_accounts_once_sign_in_is_set_up(): void
    {
        $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'consume-identity-tombstones'));

        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->runInBackground, 'It must not hold up the emails.');
        $this->assertTrue($event->filtersPass($this->app));
        config(['bherila-auth.oauth_client.client_id' => null]);
        $this->assertFalse($event->filtersPass($this->app));

        Log::shouldReceive('warning')->once()->withArgs(fn (string $text): bool => str_starts_with($text, 'Something went wrong with accounts that auth-manager deleted'));
        $event->finish($this->app, 1);
    }

    public function test_the_scheduler_asks_for_merged_accounts_once_sign_in_is_set_up(): void
    {
        $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'consume-identity-merges'));

        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->runInBackground, 'It must not hold up the emails.');
        $this->assertTrue($event->filtersPass($this->app));
        config(['bherila-auth.oauth_client.client_id' => null]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    private function someone(string $subject, string $email, string $provider = 'auth-manager'): User
    {
        return tap(User::factory()->make(['name' => 'Sam Rivera', 'email' => $email])
            ->forceFill(['oauth_provider' => $provider, 'oauth_subject' => $subject]))->save();
    }

    /** Two failed backups in a row, which are worth an email. */
    private function problem(?Computer $computer = null): void
    {
        $computer ??= $this->computer;
        $set = ['id' => (string) Str::uuid(), 'name' => 'Documents', 'schedule' => ['kind' => 'daily'], 'running' => false,
            'destinations' => [['id' => (string) Str::uuid(), 'label' => 'Office', 'primary' => true]]];
        $computer->update(['last_seen_at' => now(), 'next_contact_by' => now()->addHours(2), 'sets' => [$set]]);
        foreach (['run-1', 'run-2'] as $run) {
            Run::create(['computer_id' => $computer->id, 'run_id' => $run, 'group_id' => $run, 'kind' => 'backup', 'set_id' => $set['id'],
                'destination_id' => $set['destinations'][0]['id'], 'status' => 'failed', 'trigger' => 'scheduled', 'started_at' => now()]);
        }
    }

    private function learn(string $subject): mixed
    {
        $this->deleted = [$subject];

        return $this->artisan('bherila-auth:consume-identity-tombstones');
    }

    private function signInAs(string $subject, string $email): TestResponse
    {
        $this->identity = ['sub' => $subject, 'name' => 'Sam Rivera', 'email' => $email, 'email_verified' => true];
        parse_str((string) parse_url((string) $this->get('/oauth/redirect')->headers->get('Location'), PHP_URL_QUERY), $query);

        return $this->get('/oauth/callback?'.http_build_query(['code' => 'code', 'state' => $query['state']]));
    }
}
