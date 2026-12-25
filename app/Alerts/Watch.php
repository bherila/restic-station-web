<?php

namespace App\Alerts;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Whether anyone is looking after the computers. If this server stops, nobody gets an alert. */
final class Watch
{
    /** Longer than one run may take, plus the wait for the next. */
    private const int MINUTES_UNTIL_LATE = 30;

    private const int HOURS_OF_BREAK = 1;

    /** @return CarbonImmutable since when there was no longer break */
    public function look(): CarbonImmutable
    {
        $before = $this->row();
        $since = $before->watching_since === null || $this->isOlder($before->looked_at, now()->subHours(self::HOURS_OF_BREAK))
            ? CarbonImmutable::now() : CarbonImmutable::parse($before->watching_since);
        $this->write(['watching_since' => $since, 'looked_at' => now()]);

        return $since;
    }

    public function finish(): void
    {
        $this->write(['finished_at' => now()]);
    }

    /** Whether alerts go out. False as soon as something keeps even one person from getting theirs. */
    public function isFine(): bool
    {
        return Email::isSetUp()
            && ! $this->isOlder($this->row()->finished_at, now()->subMinutes(self::MINUTES_UNTIL_LATE))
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

    private function isOlder(?string $time, \DateTimeInterface $than): bool
    {
        return $time === null || CarbonImmutable::parse($time)->isBefore($than);
    }
}
