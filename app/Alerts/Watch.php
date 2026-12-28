<?php

namespace App\Alerts;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Whether anyone is looking after the computers. If this server stops, nobody gets an alert. */
final class Watch
{
    /** A run that was killed keeps the next ones out for 20 minutes, and one can take 10. */
    private const int MINUTES_UNTIL_LATE = 40;

    /** A shorter break is no reason that a computer is days late. */
    private const int MINUTES_OF_BREAK = 60;

    private const int MOST_MINUTES_TO_REPORT = 24 * 60;

    /**
     * After a break of this server, computers get a quarter of its length to report, up to a day: they
     * may have tried in vain. Not more, or a server that is off every night would never call one silent.
     *
     * @return bool whether a computer that is overdue counts as silent now
     */
    public function look(): bool
    {
        $before = $this->row();
        $now = CarbonImmutable::now();
        $break = $before->looked_at === null ? INF : CarbonImmutable::parse($before->looked_at)->diffInMinutes($now);
        $from = CarbonImmutable::parse($before->silence_counts_from ?? $now);
        if ($break > self::MINUTES_OF_BREAK) {
            $from = $from->max($now->addMinutes((int) min($break / 4, self::MOST_MINUTES_TO_REPORT)));
        }
        // Later only if the clock was wrong.
        $from = $from->min($now->addMinutes(self::MOST_MINUTES_TO_REPORT));
        $this->write(['silence_counts_from' => $from, 'looked_at' => $now]);

        return $from->lessThanOrEqualTo($now);
    }

    public function finish(): void
    {
        $this->write(['finished_at' => now()]);
    }

    /** Whether alerts go out. False as soon as something keeps even one person who has access from getting theirs. */
    public function isFine(): bool
    {
        $finished = $this->row()->finished_at;

        return Email::isSetUp()
            // Not in the future either, which is from when the clock was wrong.
            && $finished !== null && abs(CarbonImmutable::parse($finished)->diffInMinutes(now())) <= self::MINUTES_UNTIL_LATE
            && User::where('alert_email_failing_since', '<', now()->subHours(Email::HOURS_OF_TRYING))->doesntExist();
    }

    private function row(): object
    {
        return DB::table('alert_watch')->where('id', 1)->sole();
    }

    /** @param  array<string, mixed>  $values */
    private function write(array $values): void
    {
        DB::table('alert_watch')->where('id', 1)->update($values);
    }
}
