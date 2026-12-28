<?php

namespace App\Http\Controllers;

use App\Models\Invitation;
use App\People\Invitations;
use App\People\RoleRefused;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationActorNotEligible;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationInvalid;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotPermitted;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Managers let someone new in. auth-manager does the inviting, and can refuse. */
final readonly class InvitationsController
{
    public function __construct(private Invitations $invitations) {}

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_manager, 403);
        $email = $request->validate(['email' => ['required', 'string', 'email', 'max:255']])['email'];
        $issued = $this->ask(fn () => $this->invitations->send($request->user(), $email));

        // The link lets the person in, so only who asked gets it, once.
        return response()->json(['data' => ['link' => $issued->link(), 'emailSent' => $issued->emailSent]])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, string $id): Response
    {
        abort_unless($request->user()->is_manager, 403);
        $invitation = Invitation::findOrFail($id);
        $this->ask(fn () => $this->invitations->revoke($request->user(), $invitation));

        return response()->noContent();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $ask
     * @return T
     */
    private function ask(Closure $ask): mixed
    {
        abort_unless(Invitations::available(), 503, 'Invitations are not set up.');
        try {
            return $ask();
        } catch (RoleRefused $refused) {
            abort($refused->status, $refused->getMessage());
        } catch (ApplicationInvitationException $refused) {
            $status = match (true) {
                $refused instanceof ApplicationInvitationInvalid => 422,
                $refused instanceof ApplicationInvitationConflict => 409,
                $refused instanceof ApplicationInvitationRateLimited => 429,
                $refused instanceof ApplicationInvitationNotPermitted, $refused instanceof ApplicationInvitationActorNotEligible => 403,
                Invitations::isLost($refused) => 504,
                default => 503,
            };
            // Only a reason. The package leaves addresses, links and keys out of it.
            report_if($status >= 500, $refused);
            abort($status, $refused->getMessage());
        }
    }
}
