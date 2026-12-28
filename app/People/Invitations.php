<?php

namespace App\People;

use App\Models\Change;
use App\Models\Invitation;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\IssuedInvitation;
use Closure;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Asks auth-manager to let someone new in. It sends the email and checks who accepts. Here we only
 * remember who was asked. An invitation gives no role: whoever accepts it sees their own computers.
 */
final readonly class Invitations
{
    public function __construct(private ApplicationInvitations $provider) {}

    /** Whether this console has what it needs to ask. auth-manager may still refuse. */
    public static function available(): bool
    {
        $settings = config('bherila-auth.application_invitations');

        return $settings['key_id'] && ($settings['private_key'] || is_readable((string) $settings['private_key_path']));
    }

    /**
     * Also for someone who was invited before: their old link stops working.
     *
     * @throws RoleRefused|ApplicationInvitationException
     */
    public function send(User $by, #[SensitiveParameter] string $email): IssuedInvitation
    {
        $email = strtolower($email);
        if (User::whereRaw('lower(email) = ?', [$email])->exists()) {
            throw new RoleRefused(409, 'They are here already.');
        }

        return $this->alone($email, function () use ($by, $email): IssuedInvitation {
            // Written down before asking. auth-manager may make the invitation and send the email even
            // when its answer never arrives, and then the one that was known no longer counts.
            $before = Invitation::firstWhere('email', $email);
            $invitation = Invitation::updateOrCreate(['email' => $email], ['invitation_id' => null, 'invited_by' => $by->id, 'expires_at' => now()->addDays(30)]);
            try {
                return $this->create($by, $invitation);
            } catch (ApplicationInvitationException|InvalidArgumentException $refused) {
                if ($refused instanceof InvalidArgumentException || ! self::isLost($refused)) {
                    $before === null ? $invitation->delete() : $invitation->update($before->only(['invitation_id', 'invited_by', 'expires_at']));
                }
                throw $refused;
            }
        });
    }

    /** Whether auth-manager may have done what it was asked, without us hearing about it. */
    public static function isLost(ApplicationInvitationException $problem): bool
    {
        return in_array($problem->error, [ApplicationInvitationError::Unavailable, ApplicationInvitationError::InvalidResponse], true);
    }

    /** @throws ApplicationInvitationException */
    private function create(User $by, Invitation $invitation): IssuedInvitation
    {
        $issued = $this->provider->create((string) $by->oauth_subject, $invitation->email);
        $invitation->update(['invitation_id' => $issued->id, 'expires_at' => $issued->expiresAt]);

        return $issued;
    }

    /** @throws RoleRefused|ApplicationInvitationException */
    public function revoke(User $by, Invitation $invitation): void
    {
        $this->alone($invitation->email, function () use ($by, $invitation): void {
            // Someone may have sent it again since, and only the last one works.
            $invitation = $invitation->fresh();
            if ($invitation === null) {
                return;
            }
            if ($invitation->invitation_id === null) {
                // Only a new one tells us which to end, and it ends any that was made before.
                $this->create($by, $invitation);
            }
            try {
                $this->provider->revoke((string) $by->oauth_subject, $invitation->invitation_id);
            } catch (ApplicationInvitationNotFound) {
                // Gone there already.
            } catch (ApplicationInvitationConflict $conflict) {
                if ($conflict->error === ApplicationInvitationError::InvitationAccepted) {
                    // They can sign in now, and will be in the list of people once they do.
                    $invitation->delete();
                }
                throw $conflict;
            }
            $invitation->delete();
        });
    }

    /**
     * One at a time for each address. Otherwise what is remembered here could be another invitation than the
     * one that works.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     *
     * @throws RoleRefused
     */
    private function alone(#[SensitiveParameter] string $email, Closure $do): mixed
    {
        // Longer than asking auth-manager takes.
        $lock = Cache::lock('invitation:'.hash('sha256', $email), 60);
        if (! $lock->get()) {
            throw new RoleRefused(429, 'Someone else is just inviting them, or ending their invitation.');
        }
        try {
            return $do();
        } finally {
            $lock->release();
        }
    }

    /** Someone signed in for the first time. */
    public static function joined(User $person): void
    {
        $invitation = Invitation::with('inviter')->firstWhere('email', strtolower($person->email));
        Change::note(Change::JOINED, $invitation?->inviter, $person);
        $invitation?->delete();
    }
}
