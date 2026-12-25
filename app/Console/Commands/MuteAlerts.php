<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** For someone whose mailbox is gone: otherwise /health fails for good, and hides the next problem. */
#[Signature('alerts:mute {email? : Whose alerts to turn off. Without it, lists who can’t be reached}')]
#[Description('List people whose alerts can’t be sent, or turn someone’s alerts off')]
final class MuteAlerts extends Command
{
    public function handle(): int
    {
        if ($this->argument('email') === null) {
            foreach (User::whereNotNull('alert_email_failing_since')->orderBy('id')->get() as $person) {
                $this->line("$person->email since {$person->alert_email_failing_since->toDateTimeString()} UTC");
            }

            return self::SUCCESS;
        }

        // Several people can have the same address, for example with accounts from different places.
        $people = User::whereRaw('lower(email) = ?', [strtolower($this->argument('email'))])->get();
        if ($people->isEmpty()) {
            $this->error('Nobody here has this address.');

            return self::FAILURE;
        }
        $people->each(fn (User $person) => $person->forceFill([
            'alert_backup_failed' => false, 'alert_silent' => false, 'alert_damaged' => false,
            'alert_email_failing_since' => null, 'alert_email_tried_at' => null,
        ])->save());
        $this->info('They get no more alerts, until they turn them on again under Alerts.');

        return self::SUCCESS;
    }
}
