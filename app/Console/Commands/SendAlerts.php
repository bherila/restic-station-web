<?php

namespace App\Console\Commands;

use App\Alerts\Email;
use App\Alerts\Scan;
use App\Alerts\Watch;
use App\Auth\Access;
use App\Models\Computer;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Looks at every computer and sends the emails. The scheduler runs it (routes/console.php). */
#[Signature('alerts:send')]
#[Description('Look for problems with backups, and email their owners once about each')]
final class SendAlerts extends Command
{
    /** Longer than a run can take, or two could send the same email. */
    private const int SECONDS_LOCKED = 1200;

    private const int SECONDS_TO_START_SENDING = 600;

    /** A mail server can take a while to confirm an email it already has. Giving up would send it again. */
    private const int SECONDS_TO_ANSWER = 120;

    public function handle(Watch $watch, Scan $scan, Email $email, Access $access): int
    {
        $lock = Cache::lock('alerts:send', self::SECONDS_LOCKED);
        if (! $lock->get()) {
            $this->info('Another one is running.');

            return self::SUCCESS;
        }

        try {
            return $this->lookAndSend($watch, $scan, $email, $access) ? self::SUCCESS : self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    /** @return bool whether nothing went wrong. One computer or person must not hold up the others. */
    private function lookAndSend(Watch $watch, Scan $scan, Email $email, Access $access): bool
    {
        $deadline = now()->addSeconds(self::SECONDS_TO_START_SENDING);
        $silenceCounts = $watch->look();

        $computers = Computer::whereNull('disconnected_at')->orWhereHas('alerts')->pluck('id');
        $done = $this->each($computers, fn (string $id) => $scan->computer($id, $silenceCounts));

        // Checked here too, because this can have other settings than the web server. It isn't finished,
        // so /health says so. It isn't an error either, or the log of a first try would be full of them.
        if (! Email::isSetUp()) {
            $this->warn('There are no mail settings, so nothing was sent.');

            return $done;
        }

        config(['mail.mailers.smtp.timeout' => self::SECONDS_TO_ANSWER]);
        $people = User::whereNotNull('alert_email_failing_since')->orWhereHas('computers.alerts',
            fn ($query) => $query->whereNull('mailed_at')->orWhereNotNull('solved_at'))->pluck('id');
        $done = $this->each($people, function (int $id) use ($email, $access, $deadline): void {
            throw_if(now()->isAfter($deadline), 'Sending alerts takes too long. The rest waits for the next run.');
            $person = User::find($id);
            if ($person === null) {
                return;
            }
            if ($access->isWithdrawn($person)) {
                // What is new stays new, for when they get their access back.
                $email->works($person);
                $this->line("Person $id has no access now.");

                return;
            }
            $this->line($email->tell($person) ? "Told person $id." : "Couldn’t reach person $id.");
        }) && $done;

        if ($done) {
            $watch->finish();
        }

        return $done;
    }

    /** @param  Collection<int, mixed>  $ids */
    private function each(Collection $ids, callable $do): bool
    {
        $done = true;
        foreach ($ids as $id) {
            try {
                $do($id);
            } catch (Throwable $error) {
                report($error);
                $done = false;
            }
        }

        return $done;
    }
}
