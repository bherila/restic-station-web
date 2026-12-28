<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\Invitation;
use App\Models\User;
use App\People\Invitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\Testing\FakeApplicationInvitations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ChecksDescription;
use Tests\TestCase;

/** Letting someone new in, through auth-manager. */
final class InvitationsTest extends TestCase
{
    use ChecksDescription, RefreshDatabase;

    private FakeApplicationInvitations $provider;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['bherila-auth.application_invitations.key_id' => 'console', 'bherila-auth.application_invitations.private_key' => 'a key']);
        $this->provider = FakeApplicationInvitations::swap();
        $this->manager = User::factory()->create(['name' => 'Alex Rivera', 'email' => 'alex@example.com']);
        $this->manager->forceFill(['is_manager' => true, 'oauth_provider' => 'auth-manager', 'oauth_subject' => 'subject1'])->save();
        $this->actingAs($this->manager);
    }

    public function test_a_manager_invites_someone(): void
    {
        $this->travelTo('2026-03-01T12:00:00Z');
        $answer = $this->postJson('/api/v1/invitations', ['email' => 'Kim@example.com'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.emailSent', true);
        // The test signs in without the cookie that a browser sends.
        app(Request::class)->cookies->set('session', 'x');
        $this->assertRequestDescribed('post', '/api/v1/invitations');
        $this->assertDescribed($answer, 'post', '/api/v1/invitations');
        $this->assertStringStartsWith('https://', $answer->json('data.link'));
        $this->provider->assertCreated('kim@example.com', actor: 'subject1');

        $people = $this->getJson('/api/v1/people')->assertOk();
        $this->assertDescribed($people, 'get', '/api/v1/people');
        $id = Invitation::sole()->id;
        $this->assertSame([['id' => $id, 'email' => 'kim@example.com', 'expiresAt' => '2026-03-08T12:00:00Z', 'invitedBy' => 'Alex Rivera']], $people->json('data.invitations'));
        // The link lets someone in, and nothing here keeps it.
        $this->assertStringNotContainsString($answer->json('data.link'), $people->getContent().json_encode(Invitation::sole()));

        // Again: a new link, still one invitation.
        $this->travel(1)->days();
        $again = $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $this->assertNotSame($answer->json('data.link'), $again->json('data.link'));
        $this->assertSame([$id, 2, '2026-03-09'], [Invitation::sole()->id, Invitation::sole()->invitation_id, Invitation::sole()->expires_at->toDateString()]);
    }

    public function test_only_a_manager_can(): void
    {
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $this->actingAs(User::factory()->create());

        $this->assertDescribed($this->postJson('/api/v1/invitations', ['email' => 'lee@example.com'])->assertForbidden(), 'post', '/api/v1/invitations');
        $this->assertDescribed($this->deleteJson('/api/v1/invitations/'.Invitation::sole()->id)->assertForbidden(), 'delete', '/api/v1/invitations/{id}');
        $this->getJson('/api/v1/people')->assertJsonPath('data.invitations', null);
        $this->provider->assertRequestCount(1);
    }

    public function test_someone_who_is_here_is_not_invited(): void
    {
        User::factory()->create(['email' => 'Kim@example.com']);
        $this->assertDescribed($this->postJson('/api/v1/invitations', ['email' => 'KIM@example.com'])->assertConflict(), 'post', '/api/v1/invitations');
        $this->postJson('/api/v1/invitations', ['email' => 'nobody'])->assertUnprocessable();
        $this->postJson('/api/v1/invitations')->assertUnprocessable();
        $this->provider->assertNothingRequested();
    }

    public function test_an_invitation_can_be_ended(): void
    {
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $address = '/api/v1/invitations/'.Invitation::sole()->id;

        $this->assertDescribed($this->deleteJson($address)->assertNoContent(), 'delete', '/api/v1/invitations/{id}');
        $this->provider->assertRevoked(1, actor: 'subject1');
        $this->assertSame(0, Invitation::count());
        $this->deleteJson($address)->assertNotFound();
    }

    public function test_one_that_was_sent_again_meanwhile_is_the_one_that_ends(): void
    {
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $seen = Invitation::sole();
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();

        app(Invitations::class)->revoke(auth()->user(), $seen);

        $this->provider->assertRevoked(2, actor: 'subject1');
        $this->assertSame(0, Invitation::count());
    }

    public function test_two_managers_take_turns_with_an_address(): void
    {
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $address = '/api/v1/invitations/'.Invitation::sole()->id;
        $other = Cache::lock('invitation:'.hash('sha256', 'kim@example.com'), 60);
        $this->assertTrue($other->get());

        $this->assertDescribed($this->deleteJson($address)->assertTooManyRequests(), 'delete', '/api/v1/invitations/{id}');
        $this->postJson('/api/v1/invitations', ['email' => 'Kim@example.com'])->assertTooManyRequests();
        $this->postJson('/api/v1/invitations', ['email' => 'lee@example.com'])->assertOk();
        $this->provider->assertRequestCount(2);

        $other->release();
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $this->deleteJson($address)->assertNoContent();
        $this->assertSame(['lee@example.com'], Invitation::pluck('email')->all());
    }

    public function test_one_that_was_accepted_meanwhile_is_not_ended(): void
    {
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $this->provider->accept(1);

        $this->assertDescribed($this->deleteJson('/api/v1/invitations/'.Invitation::sole()->id)->assertConflict(), 'delete', '/api/v1/invitations/{id}');
        $this->assertSame(0, Invitation::count());
    }

    public function test_one_that_auth_manager_forgot_can_be_ended_here(): void
    {
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $this->provider->refuseNext('revoke', ApplicationInvitationError::InvitationNotFound);
        $this->deleteJson('/api/v1/invitations/'.Invitation::sole()->id)->assertNoContent();
        $this->assertSame(0, Invitation::count());
    }

    /** @return array<string, array{ApplicationInvitationError, int}> */
    public static function refusals(): array
    {
        return [
            'the manager has no access there' => [ApplicationInvitationError::ActorNotEligible, 403],
            'its rules say no' => [ApplicationInvitationError::InviteNotPermitted, 403],
            'two at once' => [ApplicationInvitationError::ConcurrentInvitation, 409],
            'too many' => [ApplicationInvitationError::RateLimited, 429],
            'it cannot send email' => [ApplicationInvitationError::MailUnavailable, 503],
            'it is not enabled there' => [ApplicationInvitationError::ApplicationNotEnabled, 503],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_changes_nothing(ApplicationInvitationError $why, int $status): void
    {
        $this->provider->refuseNext('create', $why);
        $this->assertDescribed($this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertStatus($status), 'post', '/api/v1/invitations');
        $this->assertSame(0, Invitation::count());

        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $this->provider->refuseNext('revoke', $why);
        $this->deleteJson('/api/v1/invitations/'.Invitation::sole()->id)->assertStatus($status);
        $this->assertSame(1, Invitation::count());
    }

    public function test_a_lost_answer_is_never_taken_for_no_invitation(): void
    {
        foreach ([ApplicationInvitationError::Unavailable, ApplicationInvitationError::InvalidResponse] as $lost) {
            $this->provider->refuseNext('create', $lost);
            $this->assertDescribed($this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertStatus(504), 'post', '/api/v1/invitations');
            $this->assertNull(Invitation::sole()->invitation_id);
        }
        $people = $this->getJson('/api/v1/people')->assertJsonPath('data.invitations.0.expiresAt', null);
        $this->assertDescribed($people, 'get', '/api/v1/people');

        // A refusal says nothing about the one before.
        $this->provider->refuseNext('create', ApplicationInvitationError::RateLimited);
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertTooManyRequests();
        $this->assertNull(Invitation::sole()->invitation_id);

        // Ending it makes sure that no link works, and never says so without knowing.
        $address = '/api/v1/invitations/'.Invitation::sole()->id;
        $this->provider->refuseNext('create', ApplicationInvitationError::Unavailable);
        $this->assertDescribed($this->deleteJson($address)->assertStatus(504), 'delete', '/api/v1/invitations/{id}');
        $this->assertNull(Invitation::sole()->invitation_id);
        $this->deleteJson($address)->assertNoContent();
        $this->provider->assertRevoked(1, actor: 'subject1');
        $this->assertSame(0, Invitation::count());
    }

    public function test_a_lost_answer_forgets_which_invitation_was_known_and_a_refusal_does_not(): void
    {
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $before = Invitation::sole()->getAttributes();
        $this->provider->refuseNext('create', ApplicationInvitationError::RateLimited);
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertTooManyRequests();
        $this->assertEquals($before, Invitation::sole()->getAttributes());

        $this->provider->refuseNext('create', ApplicationInvitationError::Unavailable);
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertStatus(504);
        $this->assertSame([$before['id'], null], [Invitation::sole()->id, Invitation::sole()->invitation_id]);

        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $this->assertSame(2, Invitation::sole()->invitation_id);
    }

    public function test_someone_who_gets_an_invited_address_is_no_longer_waited_for(): void
    {
        $person = User::factory()->create(['email' => 'sam@example.com']);
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $person->update(['name' => 'Sam']);
        $this->assertSame(1, Invitation::count());
        $person->update(['email' => 'Kim@example.com']);
        $this->assertSame(0, Invitation::count());
    }

    public function test_without_keys_nobody_is_asked(): void
    {
        foreach ([['key_id' => null], ['private_key' => null], ['private_key' => null, 'private_key_path' => '/nowhere.pem']] as $missing) {
            config(['bherila-auth.application_invitations' => [...config('bherila-auth.application_invitations'), 'key_id' => 'console', 'private_key' => 'a key', ...$missing]]);
            $this->getJson('/api/v1/people')->assertJsonPath('data.invitations', null);
            $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertServiceUnavailable();
        }
        $this->provider->assertNothingRequested();
    }

    public function test_the_log_says_who_joined_and_who_invited_them(): void
    {
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        foreach (['Kim@example.com', 'lee@example.com'] as $number => $email) {
            (new User)->forceFill(['name' => strtok($email, '@'), 'email' => $email, 'oauth_provider' => 'auth-manager', 'oauth_subject' => "new$number"])->save();
        }

        $this->assertSame(0, Invitation::count());
        $this->assertSame([['lee', null], ['Kim', 'Alex Rivera']], array_map(fn (array $change) => [$change['person']['name'], $change['madeBy']['name'] ?? null],
            $this->getJson('/api/v1/changes')->json('data')));
        $this->assertSame([Change::JOINED], Change::distinct()->pluck('what')->all());
    }

    public function test_an_address_that_nobody_used_is_forgotten_after_a_month(): void
    {
        $this->postJson('/api/v1/invitations', ['email' => 'kim@example.com'])->assertOk();
        $this->travel(36)->days();
        $this->artisan('model:prune', ['--model' => [Invitation::class]])->assertSuccessful();
        $this->assertSame(1, Invitation::count());
        $this->travel(2)->days();
        $this->artisan('model:prune', ['--model' => [Invitation::class]])->assertSuccessful();
        $this->assertSame(0, Invitation::count());
    }
}
