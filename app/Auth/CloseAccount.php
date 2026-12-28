<?php

namespace App\Auth;

use App\Computers\Settings;
use App\Models\Change;
use App\Models\Computer;
use App\Models\ConnectionRequest;
use App\Models\User;
use BWH\Auth\OAuth\Lifecycle\IdentityTombstone;
use BWH\Auth\OAuth\Lifecycle\IdentityTombstoneHandler;
use Illuminate\Support\Facades\DB;

/**
 * Ends everything that someone could do here after auth-manager deleted their account. The history of
 * their computers stays, without a name or an address, until a manager can decide about it.
 *
 * The account stays too, because its subject then can't start a new one. Nothing can sign in to it.
 */
final class CloseAccount implements IdentityTombstoneHandler
{
    public function handle(IdentityTombstone $tombstone): void
    {
        DB::transaction(function () use ($tombstone): void {
            $person = User::where('oauth_provider', $tombstone->provider)->where('oauth_subject', $tombstone->subject)->first();
            if ($person === null) {
                return;
            }

            // Requests before the account, as in Connections::confirm(), so that the two don't wait for each other.
            ConnectionRequest::where('user_id', $person->id)->delete();
            $person = User::lockForUpdate()->find($person->id);
            if ($person === null) {
                return;
            }

            Computer::whereBelongsTo($person)->lockForUpdate()->get()
                // Returns nothing, because each() stops at false, which is the answer for one that was disconnected before.
                ->each(function (Computer $computer): void {
                    $computer->disconnect();
                });
            DB::table('sessions')->where('user_id', $person->id)->delete();

            DB::table('looks_after')->where('carer_id', $person->id)->orWhere('person_id', $person->id)->delete();

            // Someone else may get the address, and addresses are unique.
            $person->forceFill(['name' => '', 'is_manager' => false, 'email' => "deleted-$person->id", 'email_verified_at' => null, 'remember_token' => null,
                'alert_email_failing_since' => null, 'alert_email_tried_at' => null])->save();
            $person->delete();
            Settings::roleEnded($person);
            // One line for all that ended with it.
            Change::note(Change::CLOSED, null, $person);
        }, attempts: 3);
    }
}
