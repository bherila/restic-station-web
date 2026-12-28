<?php

namespace Tests\Feature;

use App\Models\Computer;
use App\Models\User;
use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Http\Middleware\EnsureCredentialVersion;
use BWH\AuthManager\Http\Middleware\RequireRecentPasskeyAuthentication;
use BWH\AuthManager\Models\IdentityMerge;
use BWH\AuthManager\Models\PassportClient;
use BWH\AuthManager\Models\User as SignInUser;
use BWH\AuthManager\Services\IdentityMerges;
use BWH\AuthManager\Services\IdentityRetirement;
use BWH\AuthManager\Services\IdentityTombstonePurger;
use BWH\AuthManager\Services\ProviderAdministrators;
use Closure;
use Dotenv\Dotenv;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/** The console with auth-manager inside it, at /auth: a real one, in this test's database. */
final class EmbeddedSignInTest extends TestCase
{
    use DatabaseMigrations;

    private const string ORIGIN = 'http://localhost';

    private const array MANAGER = ['--name' => 'Alex Rivera', '--email' => 'alex@example.com'];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/restic-station-web-'.Str::uuid();
        mkdir($this->directory, 0700);
        file_put_contents($this->directory.'/.env', "APP_NAME=Example\nOAUTH_PROVIDER_URL=https://auth.example.com\nOAUTH_CLIENT_ID=\nOAUTH_CLIENT_SECRET=\n");
        // The app decides at start whether auth-manager runs in it.
        $this->environment([
            'AUTH_MANAGER_EMBEDDED' => 'true',
            'AUTH_MANAGER_EMBEDDED_KEYS_PATH' => $this->directory.'/keys',
            'SESSION_DRIVER' => 'database',
            'AUTH_MANAGER_RECOVERY_HIGH_WATER_PATH' => $this->directory.'/high-water.json',
            'AUTH_MANAGER_APPLICATION_INVITATION_NONCE_CONNECTION' => 'used-requests',
        ]);

        parent::setUp();

        $this->app->useEnvironmentPath($this->directory);
        // auth-manager remembers used requests only in a database that lasts, which one in memory doesn't.
        touch($this->directory.'/used-requests.sqlite');
        config(['database.connections.used-requests' => ['driver' => 'sqlite', 'database' => $this->directory.'/used-requests.sqlite', 'prefix' => '']]);
        Schema::connection('used-requests')->create('bherila_auth_delegated_nonces', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->unsignedBigInteger('expires_at');
        });
        config(['bherila-auth.oauth_client.client_id' => null, 'bherila-auth.oauth_client.client_secret' => null]);
    }

    /** The tables of auth-manager are not in the app's migrations, so everything goes at the end. */
    public function runDatabaseMigrations(): void
    {
        // A second connection to :memory: would be a second, empty database.
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection('auth-manager')->setPdo(DB::connection()->getPdo());
        }
        $this->artisan('migrate:fresh')->assertSuccessful();
        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('db:wipe');
            RefreshDatabaseState::$migrated = false;
            RefreshDatabaseState::$inMemoryConnections = [];
        });
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Passport::$keyPath = null;
        $this->environment(['AUTH_MANAGER_EMBEDDED' => 'false', 'AUTH_MANAGER_EMBEDDED_KEYS_PATH' => null, 'SESSION_DRIVER' => 'array', 'AUTH_MANAGER_RECOVERY_HIGH_WATER_PATH' => null,
            'AUTH_MANAGER_APPLICATION_INVITATION_NONCE_CONNECTION' => null]);
        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_the_first_manager_signs_in_with_an_emailed_code_after_one_command(): void
    {
        $this->install()->assertSuccessful();

        $this->answerOwnRequests();
        $authorize = (string) $this->browse('/oauth/redirect')->headers->get('Location');
        $this->assertStringStartsWith(self::ORIGIN.'/auth/oauth/authorize?', $authorize);
        $this->browse($authorize)->assertRedirect(self::ORIGIN.'/auth/login');

        $attempt = $this->browse('/auth/login/email-code', ['email' => 'alex@example.com'])->assertOk()->json('attempt_token');
        $back = $this->browse('/auth/api/auth/two-factor/verify', ['attempt_token' => $attempt, 'code' => $this->emailedCode()])
            ->assertOk()->json('redirect');
        $callback = (string) $this->browse($back)->headers->get('Location');
        $this->assertStringStartsWith(self::ORIGIN.'/oauth/callback?', $callback);
        $this->browse($callback)->assertRedirect('/');

        $account = User::sole();
        $this->assertSame(['Alex Rivera', 'alex@example.com', 'auth-manager'], [$account->name, $account->email, $account->oauth_provider]);
        $this->assertTrue(Str::isUlid($account->oauth_subject), 'A subject that counts from 1 could be someone else at another auth-manager.');
        $this->browse('/api/v1/me')->assertOk();
    }

    public function test_a_manager_invites_someone_through_auth_manager(): void
    {
        $this->install()->assertSuccessful();
        $this->signInAsFirstManager();
        User::sole()->forceFill(['is_manager' => true])->save();

        // It invites nobody while emails only go to a log or stay in memory, so this one has another name.
        $this->browse('/api/v1/invitations', ['email' => 'kim@example.com'])->assertServiceUnavailable();
        $post = new ArrayTransport;
        Mail::extend('post', fn () => $post);
        config(['mail.mailers.post' => ['transport' => 'post'], 'mail.default' => 'post']);

        $answer = $this->browse('/api/v1/invitations', ['email' => 'kim@example.com']);
        $this->assertSame(200, $answer->status(), (string) $answer->getContent());
        $this->assertTrue($answer->json('data.emailSent'));
        $this->assertStringStartsWith(self::ORIGIN.'/auth/', $answer->json('data.link'));
        $this->assertSame('kim@example.com', $post->messages()->sole()->getEnvelope()->getRecipients()[0]->getAddress());

        // The same keys again, or auth-manager wouldn't know the console after another run.
        $keys = file_get_contents($this->directory.'/keys/invitations-private.pem');
        unlink($this->directory.'/keys/invitations-public.pem');
        $this->artisan('sign-in:install')->assertSuccessful();
        $this->assertSame($keys, file_get_contents($this->directory.'/keys/invitations-private.pem'));
        $this->assertSame(0600, fileperms($this->directory.'/keys/invitations-private.pem') & 0777);
        $this->browse('/api/v1/invitations', ['email' => 'lee@example.com'])->assertOk();
    }

    public function test_deleting_a_person_at_auth_manager_ends_their_access_here(): void
    {
        $this->install()->assertSuccessful();
        $this->signInAsFirstManager();
        $this->browse('/api/v1/me')->assertOk();
        $computer = Computer::factory()->for(User::sole())->create();

        $this->inAuthManager(fn () => DB::transaction(fn () => app(IdentityRetirement::class)->retire(SignInUser::query()->sole())));
        $this->artisan('bherila-auth:consume-identity-tombstones')->assertSuccessful();

        $this->assertSame(0, User::count());
        $this->assertNotNull($computer->refresh()->disconnected_at);
        $this->browse('/api/v1/me')->assertUnauthorized();
        // It heard back, so it may forget the person as well.
        $this->inAuthManager(fn () => app(IdentityTombstonePurger::class)->purgeEligible());
        $this->assertSame(0, $this->inAuthManager(fn () => SignInUser::withTrashed()->count()));
    }

    public function test_someone_whose_two_accounts_are_merged_at_auth_manager_keeps_their_computers(): void
    {
        $this->install()->assertSuccessful();
        $this->signInAsFirstManager();
        [$old, $kept] = $this->inAuthManager(fn () => SignInUser::factory()->count(2)->create(['user_role' => 'user'])->all());
        $person = tap(User::factory()->make()->forceFill(['oauth_provider' => 'auth-manager', 'oauth_subject' => $old->providerSubject()]))->save();
        $computer = Computer::factory()->for($person)->create();

        $this->inAuthManager(function () use ($old, $kept): void {
            $manager = SignInUser::query()->where('email', 'alex@example.com')->sole();
            $request = Request::create('/');
            $request->setLaravelSession($session = $this->app['session']->driver('array'));
            $session->put([
                EnsureCredentialVersion::SESSION_KEY => (int) $manager->credential_version,
                RequireRecentPasskeyAuthentication::SESSION_KEY => ['user_id' => (string) $manager->id, 'authenticated_at' => now()->timestamp],
            ]);
            $revisions = app(ProviderAdministrators::class);
            app(IdentityMerges::class)->merge($request, $manager, $kept, $old, $revisions->revision($kept->fresh()), $revisions->revision($old->fresh()));
        });
        $this->artisan('bherila-auth:consume-identity-merges')->assertSuccessful();

        $this->assertSame($kept->providerSubject(), $person->refresh()->oauth_subject);
        $this->assertTrue($computer->refresh()->user->is($person));
        $this->assertNull($computer->disconnected_at);
        $this->assertNotNull($this->inAuthManager(fn () => IdentityMerge::query()->sole()->clients()->sole()->acknowledged_at));
    }

    public function test_running_the_command_again_changes_nothing(): void
    {
        $this->install()->assertSuccessful();
        $before = file_get_contents($this->directory.'/.env');
        $key = file_get_contents($this->directory.'/keys/oauth-private.key');

        $this->useSavedSettings();
        $this->artisan('sign-in:install')->assertSuccessful();

        // Signing in goes on where the keys for inviting can't be written.
        unlink($this->directory.'/keys/invitations-private.pem');
        symlink('/nowhere/key.pem', $this->directory.'/keys/invitations-private.pem');
        $this->artisan('sign-in:install')->expectsOutputToContain('keys for inviting people could not be written')->assertSuccessful();

        $this->assertSame($before, file_get_contents($this->directory.'/.env'));
        $this->assertSame($key, file_get_contents($this->directory.'/keys/oauth-private.key'));
        $this->assertSame([1, 1], $this->inAuthManager(fn (): array => [SignInUser::query()->count(), PassportClient::query()->count()]));
    }

    public function test_running_the_command_again_repairs_lost_settings_and_follows_a_new_address(): void
    {
        $this->install()->assertSuccessful();
        $before = $this->savedSettings();

        // As if the first run stopped before it saved anything, which nothing here remembers.
        file_put_contents($this->directory.'/.env', '');
        $this->artisan('sign-in:install')->assertSuccessful();
        $after = $this->savedSettings();
        $this->assertSame($before['OAUTH_CLIENT_ID'], $after['OAUTH_CLIENT_ID']);
        $this->assertNotSame($before['OAUTH_CLIENT_SECRET'], $after['OAUTH_CLIENT_SECRET']);

        $this->useSavedSettings();
        config(['app.url' => 'https://station.example.com', 'bherila-auth.oauth_client.redirect_uri' => 'https://station.example.com/oauth/callback']);
        $this->artisan('sign-in:install')->assertSuccessful();
        $this->assertSame('https://station.example.com/auth', $this->savedSettings()['OAUTH_PROVIDER_URL']);
        $this->assertSame(['https://station.example.com/oauth/callback'], $this->inAuthManager(fn () => PassportClient::query()->sole()->redirect_uris));
    }

    public function test_the_command_does_not_replace_another_sign_in_without_a_yes(): void
    {
        config(['bherila-auth.oauth_client.base_url' => 'https://auth.example.com', 'bherila-auth.oauth_client.client_id' => 'theirs']);
        $before = file_get_contents($this->directory.'/.env');

        $this->artisan('sign-in:install', self::MANAGER)
            ->expectsConfirmation('People sign in through https://auth.example.com now. Accounts made that way do not carry over. Switch to http://localhost/auth?')
            ->expectsOutputToContain('Nothing changed.')
            ->assertFailed();

        $this->assertSame($before, file_get_contents($this->directory.'/.env'));
        $this->assertDirectoryDoesNotExist($this->directory.'/keys');
    }

    public function test_a_reset_database_is_reported_until_the_recovery_epoch_is_raised(): void
    {
        file_put_contents($this->directory.'/high-water.json', '{"epoch":1,"high_water":40}');

        $this->install()->expectsOutputToContain('AUTH_MANAGER_RECOVERY_EPOCH=2')->assertFailed();

        config(['auth-manager.recovery.epoch' => 2]);
        $this->install()->assertSuccessful();
    }

    public function test_half_a_pair_of_keys_is_replaced(): void
    {
        mkdir($this->directory.'/keys', 0700);
        file_put_contents($this->directory.'/keys/oauth-private.key', 'half');

        $this->install()->assertSuccessful();

        $this->assertStringContainsString('PRIVATE KEY', (string) file_get_contents($this->directory.'/keys/oauth-private.key'));
        $this->assertFileExists($this->directory.'/keys/oauth-public.key');
    }

    public function test_settings_that_the_app_would_not_read_are_reported(): void
    {
        file_put_contents($this->directory.'/.env', "OAUTH_CLIENT_ID=\nexport OAUTH_CLIENT_ID=\n");

        $this->install()->expectsOutputToContain('.env sets one of these more than once')->assertFailed();
    }

    public function test_an_account_that_is_no_manager_is_not_turned_into_one(): void
    {
        $this->install()->assertSuccessful();
        $this->inAuthManager(fn () => SignInUser::query()->sole()->forceFill(['user_role' => 'user'])->save());

        $capitals = ['--name' => 'Alex Rivera', '--email' => 'Alex@example.com'];
        $this->artisan('sign-in:install', $capitals)->expectsOutputToContain('auth-manager:user-roles alex@example.com --add=admin')->assertFailed();

        $this->inAuthManager(fn () => SignInUser::query()->sole()->forceFill(['disabled_at' => now()])->save());
        $this->artisan('sign-in:install', $capitals)->expectsOutputToContain('it is switched off')->assertFailed();
    }

    public function test_an_address_that_auth_manager_refuses_is_named(): void
    {
        $this->assertStringContainsString('APP_URL, which is http://192.0.2.10:8000 now', $this->failedStart(['APP_URL' => 'http://192.0.2.10:8000']));
        // Other settings are not its fault.
        $this->assertStringNotContainsString('APP_URL', $this->failedStart(['AUTH_MANAGER_RECOVERY_EPOCH' => '0']));
    }

    public function test_settings_are_shown_where_the_file_cannot_be_written(): void
    {
        unlink($this->directory.'/.env');

        $this->install()->expectsOutputToContain('OAUTH_CLIENT_SECRET=')->assertSuccessful();
    }

    public function test_nobody_gets_in_without_a_password_on_a_server_left_in_development_mode(): void
    {
        $this->install()->assertSuccessful();
        config(['app.env' => 'local']);

        $this->post('/auth/login/dev-by-id', ['user_id' => 1])->assertNotFound();
        $this->post('/auth/login/dev', ['email' => 'alex@example.com'])->assertNotFound();
        $this->get('/auth/settings')->assertRedirect('/auth/login');
    }

    public function test_the_sign_in_pages_have_a_strict_policy_of_their_own(): void
    {
        $this->install()->assertSuccessful();

        $page = $this->get('/auth/login')->assertOk();
        $policy = (string) $page->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/script-src 'self' 'nonce-([A-Za-z0-9]{40})';/", $policy, $nonce), $policy);
        $this->assertStringContainsString("style-src 'self' 'unsafe-inline';", $policy);
        // Every script inside the page may run, or it breaks without a word on the server.
        preg_match_all('/<script(?![^>]*\bsrc=)(?![^>]*application\/json)[^>]*>/', (string) $page->getContent(), $inline);
        $this->assertNotEmpty($inline[0]);
        foreach ($inline[0] as $tag) {
            $this->assertStringContainsString("nonce=\"{$nonce[1]}\"", $tag);
        }

        // Only the console's own address, not the subdomains next to it.
        $this->assertSame('max-age=31536000', $this->get('https://localhost/auth/login')->headers->get('Strict-Transport-Security'));

        $this->assertStringContainsString("script-src 'self';", (string) $this->get('/sign-in')->headers->get('Content-Security-Policy'));
        $this->get('/auth/nothing')->assertNotFound();
    }

    /** @param array<string, string> $settings */
    private function failedStart(array $settings): string
    {
        $start = Process::path(base_path())->env($settings)->run([PHP_BINARY, 'artisan', 'list']);
        $this->assertTrue($start->failed());

        return (string) preg_replace('/\s+/', ' ', $start->output().$start->errorOutput());
    }

    private function install(): PendingCommand
    {
        return $this->artisan('sign-in:install', self::MANAGER);
    }

    private function signInAsFirstManager(): void
    {
        $this->answerOwnRequests();
        $this->browse((string) $this->browse('/oauth/redirect')->headers->get('Location'));
        $attempt = $this->browse('/auth/login/email-code', ['email' => 'alex@example.com'])->json('attempt_token');
        $back = $this->browse('/auth/api/auth/two-factor/verify', ['attempt_token' => $attempt, 'code' => $this->emailedCode()])->json('redirect');
        $this->browse((string) $this->browse($back)->headers->get('Location'))->assertRedirect('/');
    }

    /** @return array<string, string|null> */
    private function savedSettings(): array
    {
        return Dotenv::parse((string) file_get_contents($this->directory.'/.env'));
    }

    /** As the app sees them the next time it starts. */
    private function useSavedSettings(): void
    {
        $saved = $this->savedSettings();
        config([
            'bherila-auth.oauth_client.base_url' => $saved['OAUTH_PROVIDER_URL'],
            'bherila-auth.oauth_client.client_id' => $saved['OAUTH_CLIENT_ID'],
            'bherila-auth.oauth_client.client_secret' => $saved['OAUTH_CLIENT_SECRET'],
        ]);
    }

    private function inAuthManager(Closure $look): mixed
    {
        return app(EmbeddedContext::class)->run($look);
    }

    /**
     * Like a browser, which keeps the cookies of the console and of auth-manager apart.
     *
     * @param  array<string, string>|null  $post
     */
    private function browse(string $address, ?array $post = null): TestResponse
    {
        // A server starts each request without what the last one left in memory.
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('redirect');
        $response = $post === null ? $this->get($address) : $this->withCredentials()->postJson($address, $post);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->withUnencryptedCookie($cookie->getName(), (string) $cookie->getValue());
        }

        return $response;
    }

    private function emailedCode(): string
    {
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->last();
        $this->assertSame('alex@example.com', $message->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertSame(1, preg_match('/\b\d{6}\b/', (string) $message->getOriginalMessage()->getTextBody(), $code));

        return $code[0];
    }

    /** The console asks auth-manager over HTTP, also when that is the same server. Here it is this test. */
    private function answerOwnRequests(): void
    {
        $this->useSavedSettings();
        Http::fake([self::ORIGIN.'/auth/*' => function (OutgoingRequest $outgoing) {
            $outer = $this->app['request'];
            $request = Request::create($outgoing->url(), $outgoing->method(), $outgoing->isForm() ? $outgoing->data() : [], server: [
                'HTTP_AUTHORIZATION' => $outgoing->header('Authorization')[0] ?? '',
                'HTTP_ACTOR_ASSERTION' => $outgoing->header('Actor-Assertion')[0] ?? '',
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => $outgoing->header('Content-Type')[0] ?? '',
            ], content: $outgoing->body());
            $answer = $this->app->make(Kernel::class)->handle($request);
            $this->app->instance('request', $outer);
            Facade::clearResolvedInstance('request');

            return Http::response((string) $answer->getContent(), $answer->getStatusCode(), ['Content-Type' => 'application/json']);
        }]);
    }

    /** @param array<string, string|null> $values */
    private function environment(array $values): void
    {
        foreach ($values as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);
            } else {
                $_ENV[$name] = $_SERVER[$name] = $value;
                putenv("{$name}={$value}");
            }
        }
    }
}
