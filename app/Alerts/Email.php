<?php

namespace App\Alerts;

use App\Mail\AlertsMail;
use App\Models\Alert;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Tells people about problems that started or ended, once each. */
final class Email
{
    /** After this, an address that can't be reached is tried less often, and /health says so. */
    public const int HOURS_OF_TRYING = 1;

    /** Whether this server has mail settings. A log file isn't a mailbox. */
    public static function isSetUp(): bool
    {
        return self::delivers((string) config('mail.default'));
    }

    /**
     * Sends one email about everything that is new. If this stops between sending it and writing that
     * down, the person gets it twice, which is better than never.
     *
     * @return bool false when it couldn't be sent
     */
    public function tell(User $person): bool
    {
        $news = Alert::with('computer')->whereRelation('computer', 'user_id', $person->id)
            ->where(fn ($query) => $query->whereNull('mailed_at')->orWhereNotNull('solved_at'))->orderBy('id')->get()
            // It may just have been connected again, and be a new one now.
            ->filter(fn (Alert $alert): bool => $alert->computer !== null);
        if ($news->isEmpty()) {
            $this->works($person);

            return true;
        }

        $longAgo = now()->subHours(self::HOURS_OF_TRYING);
        if ($person->alert_email_failing_since?->isBefore($longAgo) && $person->alert_email_tried_at?->isAfter($longAgo)) {
            return false;
        }

        [$solved, $started] = $news->partition(fn (Alert $alert): bool => $alert->solved_at !== null);
        try {
            Mail::to($person->email)->send(new AlertsMail($started, $solved));
        } catch (Throwable $error) {
            report($error);
            $person->forceFill([
                'alert_email_failing_since' => $person->alert_email_failing_since ?? now(), 'alert_email_tried_at' => now(),
            ])->save();

            return false;
        }

        DB::transaction(function () use ($started, $solved): void {
            Alert::whereKey($started->modelKeys())->update(['mailed_at' => now()]);
            Alert::whereKey($solved->modelKeys())->delete();
        });
        $this->works($person);

        return true;
    }

    public function works(User $person): void
    {
        $person->forceFill(['alert_email_failing_since' => null, 'alert_email_tried_at' => null])->save();
    }

    /** Some mailers only pass an email on to others, and could end at a log file too. */
    private static function delivers(string $mailer): bool
    {
        $settings = (array) config("mail.mailers.$mailer");

        return ! in_array($settings['transport'] ?? 'log', ['log', 'array'], true)
            && collect($settings['mailers'] ?? [])->every(self::delivers(...));
    }
}
