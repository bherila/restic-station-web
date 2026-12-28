<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class SignInTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed>|null What the identity provider says about an account; null when it is down. */
    private ?array $status = null;

    public function test_signing_in_creates_an_account_and_returns_to_the_page_that_was_asked_for(): void
    {
        $this->get('/computers/7?days=30')->assertRedirect('/sign-in');
        $this->get('/sign-in')->assertOk()->assertSee('Continue to sign in');

        $this->signInAs(['sub' => 'subject-1', 'name' => 'Alex Rivera', 'email' => 'alex@example.com', 'email_verified' => true])
            ->assertRedirect('/computers/7?days=30');

        $account = User::sole();
        $this->assertAuthenticatedAs($account);
        $this->assertSame(['Alex Rivera', 'alex@example.com', 'auth-manager', 'subject-1'],
            [$account->name, $account->email, $account->oauth_provider, $account->oauth_subject]);
    }

    public function test_an_address_that_is_not_proven_is_refused(): void
    {
        foreach ([[], ['email_verified' => false]] as $claim) {
            $this->signInAs(['sub' => 'subject-1', 'name' => 'Alex Rivera', 'email' => 'alex@example.com', ...$claim])
                ->assertForbidden();
        }

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_same_address_under_another_identity_does_not_reach_the_account(): void
    {
        $account = User::factory()->make(['email' => 'alex@example.com']);
        $account->forceFill(['oauth_provider' => 'auth-manager', 'oauth_subject' => 'subject-1'])->save();

        $this->signInAs(['sub' => 'subject-2', 'name' => 'Someone Else', 'email' => 'alex@example.com', 'email_verified' => true])
            ->assertConflict();

        $this->assertGuest();
        $this->assertSame('subject-1', User::sole()->oauth_subject);
    }

    public function test_a_server_without_sign_in_settings_says_so(): void
    {
        config(['bherila-auth.oauth_client.client_id' => null]);

        $this->get('/sign-in')->assertOk()->assertSee('set up on this server yet')->assertDontSee('Continue to sign in');
    }

    public function test_sign_in_inside_the_app_is_off_unless_asked_for(): void
    {
        $this->artisan('sign-in:install')->expectsOutputToContain('AUTH_MANAGER_EMBEDDED=true')->assertFailed();
    }

    public function test_only_the_apis_accept_data_and_only_from_someone_they_know(): void
    {
        $changing = collect(Route::getRoutes()->getRoutes())->reject(fn ($route) => in_array('GET', $route->methods(), true));

        $this->assertGreaterThan(5, $changing->count());
        foreach ($changing as $route) {
            $address = str_replace(['{change}', '{id}', '{set}'], ['1', ...array_fill(0, 2, preg_match('~/(people|invitations|settings-changes)/~', $route->uri()) ? '1' : '6f9619ff-8b86-d011-b42d-00c04fc964ff')], $route->uri());
            $this->assertStringStartsWith('api/', $address);
            if ($address !== 'api/v1/sign-out') {
                $this->json($route->methods()[0], '/'.$address)->assertUnauthorized();
            }
        }
    }

    public function test_losing_access_at_the_identity_provider_ends_the_session_here(): void
    {
        config(['bherila-auth.provider_identity.enabled' => true]);
        $this->status = ['contract_version' => 1, 'active' => true, 'subject' => 'subject-1', 'credential_version' => 3];
        $this->signInAs(['sub' => 'subject-1', 'name' => 'Alex Rivera', 'email' => 'alex@example.com', 'email_verified' => true, 'credential_version' => 3])
            ->assertRedirect('/');
        $this->getJson('/api/v1/me')->assertOk();

        $this->travel(10)->minutes();
        $this->status = null;
        $this->getJson('/api/v1/me')->assertStatus(503);

        $this->status = ['contract_version' => 1, 'active' => false];
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertGuest();
    }

    /** @param array<string, mixed> $identity */
    private function signInAs(array $identity): TestResponse
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'auth.example.com/oauth/token' => Http::response(['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 60]),
            'auth.example.com/api/oauth/user' => Http::response($identity),
            'auth.example.com/api/reconciliation/identity-status' => fn () => $this->status === null
                ? Http::response('', 503)
                : Http::response($this->status),
        ]);

        $location = $this->get('/oauth/redirect')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);

        return $this->get('/oauth/callback?'.http_build_query(['code' => 'code', 'state' => $query['state']]));
    }
}
