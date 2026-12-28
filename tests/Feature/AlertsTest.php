<?php

namespace Tests\Feature;

use App\Alerts\Scan;
use App\Mail\AlertsMail;
use App\Mail\TestMail;
use App\Models\Alert;
use App\Models\Computer;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Tests\Support\ChecksDescription;
use Tests\TestCase;

/** Who gets which email, when, and how anyone finds out that none go out. */
final class AlertsTest extends TestCase
{
    use ChecksDescription, RefreshDatabase;

    private const string KEY = 'rsc_ccccccccccccccccccccccccccccccccccccccccccc';

    private const string SET = '6F9619FF-8B86-D011-B42D-00C04FC964FF';

    private const string OFFICE = '6F9619FF-8B86-D011-B42D-00C04FC964F0';

    private const string CLOUD = '6F9619FF-8B86-D011-B42D-00C04FC964F1';

    private Computer $computer;

    private int $run = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-01T12:00:00Z');
        config(['mail.default' => 'smtp']);
        Mail::fake();
        $owner = User::factory()->create(['email' => 'sam@example.com']);
        $this->computer = Computer::factory()->for($owner)->create(['name' => 'sams-laptop', 'key_hash' => hash('sha256', self::KEY)]);
        // Someone has been looking for a while.
        DB::table('alert_watch')->update(['silence_counts_from' => '2026-01-01 00:00:00', 'looked_at' => now()]);
    }

    public function test_two_failures_in_a_row_are_one_email_and_a_good_backup_is_another(): void
    {
        $this->report(['failed', 'storage_full']);
        $this->assertSame([], $this->news());

        $this->report(['failed', 'storage_full']);
        $this->assertSame(['sams-laptop: “Documents” isn’t being backed up'], $this->news());
        $this->assertMailSays('Two backups in a row to Office failed. The storage is full.');

        // Not one every time, or every day.
        $this->report(['failed', 'storage_full'], ['failed', 'other']);
        $this->travel(2)->days();
        $this->report();
        $this->assertSame([], $this->news());

        $this->report(['success']);
        $this->assertSame(['Solved: sams-laptop backs up “Documents” again'], $this->news());
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);

        // The next time is a new problem.
        $this->report(['failed'], ['failed']);
        $this->assertCount(1, $this->news());
    }

    /** @param  list<array{string}>  $runs */
    #[DataProvider('noProblem')]
    public function test_what_is_not_two_failures_in_a_row(array $runs): void
    {
        $this->report(...$runs);
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    /** @return array<string, array{list<array{string}>}> */
    public static function noProblem(): array
    {
        return [
            'one failure' => [[['failed']]],
            'a good one between' => [[['failed'], ['success'], ['failed']]],
            'one with a warning between' => [[['failed'], ['warning'], ['failed']]],
            'good since' => [[['failed'], ['failed'], ['success']]],
            'words of a newer version' => [[['postponed'], ['postponed']]],
        ];
    }

    public function test_a_skipped_or_unknown_run_neither_starts_nor_ends_a_problem(): void
    {
        $this->report(['failed'], ['skipped'], ['failed']);
        $this->assertCount(1, $this->news());

        $this->report(['skipped'], ['postponed']);
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 1);
    }

    public function test_a_copy_that_fails_twice_is_a_problem_of_its_own(): void
    {
        $this->report(...[['success'], ['failed', 'destination_offline', 'copy', self::CLOUD], ['success'], ['failed', null, 'copy', self::CLOUD]]);

        $this->assertSame(['sams-laptop: “Documents” isn’t being copied to Cloud'], $this->news());
        $this->assertMailSays('Two copies in a row failed. Open Restic Station on that computer to see why.');

        $this->report(['success'], ['success', null, 'copy', self::CLOUD]);
        $this->assertSame(['Solved: sams-laptop copies “Documents” to Cloud again'], $this->news());
    }

    public function test_damage_is_an_email_at_once_until_a_check_is_fine(): void
    {
        $this->report(['failed', 'repository_errors', 'check']);
        $this->assertSame(['sams-laptop: a check found a problem in the backups of “Documents”'], $this->news());
        $this->assertMailSays('The repository at Office has errors.');

        // Neither a good backup nor a check that couldn't run says that it's fine again.
        $this->report(['success'], ['failed', 'destination_offline', 'check'], ['success', null, 'check', self::CLOUD]);
        $this->assertSame([], $this->news());

        $this->report(['success', null, 'check']);
        $this->assertSame(['Solved: the last check of “Documents” on sams-laptop found no errors'], $this->news());
    }

    public function test_a_check_that_could_not_run_is_not_damage(): void
    {
        $this->report(['failed', 'destination_offline', 'check'], ['failed', 'other', 'check']);
        $this->assertSame([], $this->news());
    }

    public function test_silence_starts_after_the_chosen_days_and_ends_with_a_check_in(): void
    {
        $this->report(['success']);
        // It promised to report within an hour, and the usual time is 3 days.
        $this->wait(73);
        $this->assertSame([], $this->news());
        $this->wait(1);
        $this->assertSame(['sams-laptop: no contact for 3 days'], $this->news());
        $this->assertMailSays('The last contact was on 1 March 2026 at 12:00 UTC.');
        $this->wait(100);
        $this->assertSame([], $this->news());

        $this->report();
        $this->assertSame(['Solved: sams-laptop is in contact again'], $this->news());
    }

    public function test_a_computer_that_never_reported_is_not_forgotten(): void
    {
        $this->wait(71);
        $this->assertSame([], $this->news());
        $this->wait(2);
        $this->assertSame(['sams-laptop: no report yet'], $this->news());
        $this->assertSame('new', $this->computer->refresh()->state());
    }

    public function test_one_computer_can_have_a_longer_time(): void
    {
        $address = '/api/v1/computers/'.$this->computer->id;
        $answer = $this->asOwner()->patchJson($address, ['silentAfterDays' => 14])->assertNoContent();
        $this->assertDescribed($answer, 'patch', '/api/v1/computers/{id}');
        $this->report();
        $this->wait(14 * 24);
        $this->assertSame([], $this->news());
        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.state', 'silent')->assertJsonPath('data.0.silentAfterDays', 14);

        $this->asOwner()->patchJson($address, ['silentAfterDays' => null])->assertNoContent();
        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.state', 'silent')->assertJsonPath('data.0.silentAfterDays', null);
        $this->assertCount(1, $this->news());

        $this->assertDescribed($this->asOwner()->patchJson($address, ['silentAfterDays' => 0])->assertUnprocessable(), 'patch', '/api/v1/computers/{id}');
        $this->asOwner()->patchJson($address, [])->assertUnprocessable();
    }

    public function test_choosing_a_longer_time_does_not_say_that_the_silence_is_over(): void
    {
        $this->report();
        $this->wait(80);
        $this->assertCount(1, $this->news());

        $this->choose(['silentAfterDays' => 7]);
        $this->assertSame([], $this->news());
        // Nor is it a new silence later.
        $this->wait(8 * 24);
        $this->assertSame([], $this->news());

        $this->report();
        $this->assertSame(['Solved: sams-laptop is in contact again'], $this->news());
    }

    /** The check-ins that are missing may have found nobody home. */
    public function test_after_a_break_of_this_server_computers_get_a_day_to_report(): void
    {
        $this->report();
        $this->travel(5)->days();
        $this->assertSame([], $this->news());
        // A short one after a long one doesn't cut that time short.
        $this->wait(20);
        $this->travel(2)->hours();
        $this->assertSame([], $this->news());
        $this->wait(1);
        $this->assertSame([], $this->news());
        $this->wait(2);
        $this->assertCount(1, $this->news());
    }

    public function test_a_longer_time_also_ends_a_silence_that_nobody_was_told_of(): void
    {
        Exceptions::fake();
        $this->report();
        $this->wait(74);
        $this->breakMail();
        $this->artisan('alerts:send');
        $this->assertDatabaseCount('alerts', 1);

        $this->choose(['silentAfterDays' => 7]);
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_a_server_that_is_off_most_of_every_day_still_notices_silence(): void
    {
        $this->report();
        $news = [];
        for ($day = 1; $day <= 5; $day++) {
            for ($hour = 1; $hour <= 8; $hour++) {
                $this->travel(1)->hours();
                foreach ($this->news() as $subject) {
                    $news[] = "day $day, hour $hour: $subject";
                }
            }
            $this->travel(16)->hours();
        }
        // Not right after it starts, because the computer may have tried while it was off.
        $this->assertSame(['day 4, hour 6: sams-laptop: no contact for 3 days'], $news);
    }

    public function test_a_computer_that_no_longer_says_whether_more_runs_follow_is_heard(): void
    {
        $this->more = ['moreRuns' => true];
        $this->report(['failed']);
        $this->more = [];
        $this->report(['failed']);
        $this->assertCount(1, $this->news());
    }

    public function test_the_last_run_is_the_last_that_arrived(): void
    {
        // The clock was once ahead.
        $this->startedAt = '2036-03-01T09:30:00Z';
        $this->report(['success']);
        $this->startedAt = '2026-03-01T09:30:00Z';
        $this->report(['failed'], ['failed']);
        $this->assertCount(1, $this->news());
    }

    public function test_a_history_that_is_still_arriving_is_not_news(): void
    {
        $this->more = ['moreRuns' => true];
        $this->report(['failed'], ['failed'], ['failed', 'repository_errors', 'check']);
        $this->assertSame([], $this->news());
        $this->more = [];

        $this->report(['success'], ['success', null, 'check']);
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_everything_new_is_in_one_email(): void
    {
        $this->report(['failed'], ['failed'], ['failed', 'repository_errors', 'check']);
        $this->assertCount(2, $this->news());
        $this->assertSame('Restic Station: 2 problems', $this->mail()->envelope()->subject);

        $this->report(['success'], ['failed', null, 'copy', self::CLOUD], ['failed', null, 'copy', self::CLOUD]);
        $this->assertCount(2, $this->news());
        $this->assertSame('Restic Station: 1 problem, 1 solved', $this->mail()->envelope()->subject);
    }

    public function test_the_email_goes_to_the_owner_only_and_leads_back_here(): void
    {
        Computer::factory()->create();
        $this->report(['failed'], ['failed']);
        $this->news();

        Mail::assertSent(AlertsMail::class, fn (AlertsMail $mail): bool => $mail->hasTo('sam@example.com') && count($mail->to) === 1);
        $this->assertMailSays('Choose what you hear about: http://localhost/alerts');
        $this->assertSame('auto-generated', $this->mail()->headers()->text['Auto-Submitted']);
    }

    public function test_each_person_hears_only_about_their_own_computers(): void
    {
        $this->report(['failed'], ['failed']);
        $other = Computer::factory()->create(['name' => 'other', 'created_at' => now()->subDays(9)]);
        $sent = [];
        $this->mailServer(function (Email $message) use (&$sent): void {
            $sent[$message->getTo()[0]->getAddress()] = $message->getSubject();
        });
        $this->artisan('alerts:send');

        $this->assertSame(['sam@example.com' => 'sams-laptop: “Documents” isn’t being backed up', $other->user->email => 'other: no report yet'], $sent);
    }

    /** What really goes to the mail server. */
    public function test_names_from_a_computer_stay_text_on_one_line(): void
    {
        $sent = [];
        $this->mailServer(function (Email $message) use (&$sent): void {
            $sent[] = $message;
        });

        $this->name = "A & B\r\nBcc: x@example.com\u{202E}<b>";
        $this->report(['failed'], ['failed']);
        $this->artisan('alerts:send')->assertSuccessful();

        $this->assertSame('A & B Bcc: x@example.com <b>: “Documents” isn’t being backed up', $sent[0]->getSubject());
        $this->assertCount(1, $sent[0]->getTo());
        $this->assertSame([], $sent[0]->getBcc());
        $this->assertNull($sent[0]->getHtmlBody());
        $this->assertStringStartsWith('A & B Bcc: x@example.com <b>: “Documents” isn’t being backed up'."\n", $sent[0]->getTextBody());
    }

    public function test_what_someone_turned_off_is_not_sent_and_comes_when_it_is_on_again(): void
    {
        $this->choose(['backupFailed' => false]);
        $this->report(['failed'], ['failed'], ['failed', 'repository_errors', 'check']);
        $this->assertSame(['sams-laptop: a check found a problem in the backups of “Documents”'], $this->news());

        $this->choose(['backupFailed' => true, 'damaged' => false, 'silent' => false]);
        $this->wait(80);
        $this->assertSame(['sams-laptop: “Documents” isn’t being backed up'], $this->news());
        $this->report(['success', null, 'check'], ['success', null, 'check']);
        $this->assertSame([], $this->news());
        $this->report(['failed', 'repository_errors', 'check']);
        $this->assertSame([], $this->news());
    }

    /** That isn't solved, so nobody is told that it is. */
    public function test_a_problem_that_no_longer_applies_ends_quietly(): void
    {
        $this->report(['failed'], ['failed']);
        $this->assertCount(1, $this->news());
        $this->sets = [];
        $this->report();
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);

        $this->sets = null;
        $this->report();
        $this->assertCount(1, $this->news());
        $this->asOwner()->deleteJson('/api/v1/computers/'.$this->computer->id)->assertNoContent();
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_incomplete_configuration_keeps_pending_and_notified_alerts_until_there_is_evidence(): void
    {
        $this->report(['failed'], ['failed'], ['failed', 'repository_errors', 'check']);
        $scan = fn () => app(Scan::class)->computer($this->computer->id, true);
        $scan();
        $this->assertDatabaseCount('alerts', 2);
        $original = $this->computer->refresh()->sets;
        $this->sets = [];
        $this->more = ['partialConfiguration' => true];
        $this->report();
        $scan();
        $this->assertSame(2, Alert::whereNull('mailed_at')->count());

        $this->sets = $original;
        $this->report();
        $this->assertCount(2, $this->news());
        $this->sets[0]['destinations'] = [$original[0]['destinations'][1]];
        $this->report(['failed', null, 'copy', self::CLOUD], ['failed', null, 'copy', self::CLOUD]);
        $this->assertCount(1, $this->news());
        $this->assertDatabaseCount('alerts', 3);

        $this->sets = $original;
        $this->more = ['partialConfiguration' => false];
        $this->report();
        $this->assertSame([], $this->news());
        $this->report(['success'], ['success', null, 'check']);
        $this->assertCount(2, $this->news());
        $this->sets = [];
        $this->report();
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_fresh_contact_with_missed_work_alerts_once_until_a_real_success(): void
    {
        $this->report(['success']);
        $this->sets = $this->computer->refresh()->sets;
        $this->sets[0]['nextDue'] = '2026-03-01T11:00:00Z';
        $this->more = ['needsAttention' => true];
        $this->report();
        $this->hour();
        $this->assertSame([], $this->news());
        $this->hour();
        $this->assertCount(1, $this->news());
        $this->assertMailSays('Backup to Office is overdue');
        $this->assertMailSays('Last success on 1 March 2026 at 09:30 UTC');
        $this->assertSame([], $this->news());
        $response = $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.sets.0.overdue', [
            ['kind' => 'backup', 'destination' => 'Office', 'lastSuccessAt' => '2026-03-01T09:30:00Z'],
        ]);
        $this->assertDescribed($response, 'get', '/api/v1/computers');

        $this->sets[0]['nextDue'] = '2026-03-02T11:00:00Z';
        $this->report(['failed']);
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 1);
        $this->hour(['success']);
        $this->assertCount(1, $this->news());
        $this->assertMailSays('Solved:');
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_only_a_new_copy_clears_an_offline_mirror_overdue_after_two_backups(): void
    {
        $this->report();
        $this->sets = $this->computer->refresh()->sets;
        $this->sets[0]['destinations'][1]['reachable'] = false;
        $this->report(['success']);
        $this->hour();
        $this->hour();
        $this->assertSame([], $this->news());
        $this->hour(['success']);
        $this->assertCount(1, $this->news());
        $this->assertMailSays('Copy to Cloud is overdue');
        $this->assertMailSays('No success reported');
        $this->sets[0]['destinations'][1]['reachable'] = true;
        $this->hour(['success']);
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 1);
        $this->hour(['success', null, 'copy', self::CLOUD]);
        $this->assertCount(1, $this->news());
        $this->assertMailSays('Solved:');
        $this->assertSame([], $this->news());
    }

    public function test_manual_backup_can_recover_a_missed_schedule_but_a_schedule_change_cannot(): void
    {
        $this->report(['success']);
        $this->sets = $this->computer->refresh()->sets;
        $this->sets[0]['nextDue'] = '2026-03-01T11:00:00Z';
        $this->report();
        $this->hour();
        $this->hour();
        $this->assertCount(1, $this->news());

        $this->sets[0]['schedule'] = ['kind' => 'manual'];
        unset($this->sets[0]['nextDue']);
        $this->hour();
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 1);

        $this->hour(['success', null, 'backup', self::OFFICE, 'manual']);
        $this->assertSame(['Solved: sams-laptop backs up “Documents” again'], $this->news());
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_paused_mirror_needs_its_own_success_and_can_recover_without_resuming(): void
    {
        $this->report();
        $this->sets = $this->computer->refresh()->sets;
        $this->sets[0]['destinations'][1]['reachable'] = false;
        $this->report(['success']);
        $this->hour();
        $this->hour(['success']);
        $this->assertCount(1, $this->news());

        $this->sets[0]['schedule'] = ['kind' => 'paused'];
        $this->hour(['success', null, 'backup', self::OFFICE, 'manual']);
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 1);

        $this->hour(['success', null, 'copy', self::CLOUD, 'manual']);
        $this->assertSame(['Solved: sams-laptop copies “Documents” to Cloud again'], $this->news());
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_a_future_success_does_not_hide_a_missed_backup_after_clock_correction(): void
    {
        $this->report(['success']);
        $this->sets = $this->computer->refresh()->sets;
        $this->sets[0]['nextDue'] = '2026-03-01T11:00:00Z';

        $this->startedAt = '2050-03-01T09:30:00Z';
        $this->more = ['sentAt' => '2050-03-01T12:00:00Z'];
        $this->report(['success']);
        $this->assertSame([], $this->news());

        $this->more = ['moreRuns' => true];
        $this->report();
        $this->hour();
        $this->hour();
        $this->assertSame([], $this->news());
        $this->hour();
        $this->assertCount(1, $this->news());
        $this->assertMailSays('Last success on 1 March 2026 at 09:30 UTC');

        // Another run from the same bad clock cannot stand in for a recovery either.
        $this->startedAt = '2050-03-02T09:30:00Z';
        $this->report(['success']);
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 1);

        $this->hour(['success']);
        $this->assertSame(['Solved: sams-laptop backs up “Documents” again'], $this->news());
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_future_copy_and_backup_do_not_mask_an_offline_mirror(): void
    {
        $this->startedAt = '2050-03-01T09:30:00Z';
        $this->report(['success'], ['success', null, 'copy', self::CLOUD]);
        $this->sets = $this->computer->refresh()->sets;
        $this->sets[0]['destinations'][1]['reachable'] = false;
        $this->hour(['success']);
        $this->hour();
        // The latest received success need not be the latest one with a credible time.
        $this->startedAt = '2050-03-02T09:30:00Z';
        $this->report(['success', null, 'copy', self::CLOUD]);
        $this->hour(['success']);
        $this->assertCount(1, $this->news());
        $this->assertMailSays('Copy to Cloud is overdue');
        $this->assertMailSays('No success reported');
    }

    public function test_no_overdue_alarm_on_weak_evidence_or_after_sleep(): void
    {
        $this->report();
        $set = $this->computer->refresh()->sets[0];
        $late = [...$set, 'nextDue' => '2026-03-01T10:00:00Z'];
        foreach ([
            [$set, []],
            [[...$late, 'schedule' => ['kind' => 'manual']], []],
            [[...$late, 'schedule' => ['kind' => 'paused']], []],
            [[...$late, 'running' => true], []],
            [$late, ['moreRuns' => true]],
            [$late, ['partialConfiguration' => true]],
            [$late, ['sets' => null]],
            [$late, ['sentAt' => '2050-03-01T12:00:00Z']],
        ] as [$example, $changes]) {
            $this->sets = [$example];
            $this->more = $changes;
            for ($i = 0; $i < 3; $i++) {
                $this->wait(1);
                $this->more = $changes + ['sentAt' => now()->toIso8601ZuluString()];
                $this->report();
            }
            $this->assertSame([], $this->news());
        }

        $this->sets = [[...$set, 'firstBackupOverdue' => true]];
        $this->hour();
        $this->wait(12);
        $this->assertSame([], $this->news());
        $this->hour();
        $this->assertSame([], $this->news());
        $this->hour();
        $this->hour();
        $this->assertCount(1, $this->news());
        $this->sets = [];
        $this->report();
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_overdue_work_stays_overdue_through_a_gap_and_reports_that_say_too_little(): void
    {
        $this->makeOverdue();
        $overdue = fn (): array => $this->asOwner()->getJson('/api/v1/computers')->json('data.0.sets.0.overdue');
        $office = [['kind' => 'backup', 'destination' => 'Office', 'lastSuccessAt' => '2026-03-01T09:30:00Z']];
        $this->assertSame($office, $overdue());

        // It sleeps for a night, and then reports as usual or says too little.
        foreach ([[], ['moreRuns' => true], ['partialConfiguration' => true], ['nextContactInSeconds' => null], ['sets' => null], ['sentAt' => 15], ['sentAt' => -15]] as $weak) {
            $this->wait(12);
            $minutes = $weak['sentAt'] ?? 0;
            $this->more = [...$weak, 'sentAt' => now()->addMinutes($minutes)->toIso8601ZuluString()];
            $this->report();
            $this->assertSame($office, $overdue(), json_encode($weak));
            $this->assertSame([], $this->news());
            $this->assertDatabaseCount('alerts', 1);
        }

        // While it runs, that may be the one that is missing, and the next one is due tomorrow. If nothing
        // comes of it, the computer takes that back.
        $set = $this->sets[0];
        $this->sets[0] = [...$set, 'running' => true, 'nextDue' => now()->addDay()->toIso8601ZuluString()];
        $this->hour();
        $this->assertSame([], $overdue());
        $this->wait(12);
        $this->sets[0] = $set;
        $this->hour();
        $this->assertSame($office, $overdue());

        $this->hour(['success']);
        $this->assertSame([], $overdue());
        $this->assertCount(1, $this->news());
        $this->assertMailSays('Solved:');
    }

    public function test_a_partial_list_does_not_end_overdue_work_that_it_leaves_out(): void
    {
        $this->makeOverdue();
        $all = $this->sets;
        $this->sets = [];
        $this->more = ['sentAt' => now()->toIso8601ZuluString(), 'partialConfiguration' => true];
        $this->report();
        $this->sets = $all;
        $this->hour();

        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.sets.0.overdue.0.destination', 'Office');
        $this->assertSame([], $this->news());
    }

    public function test_overdue_work_ends_when_nothing_is_due_or_its_set_is_gone(): void
    {
        $this->makeOverdue();
        [$set] = $late = $this->sets;
        $cases = [
            'paused' => [...$set, 'schedule' => ['kind' => 'paused']], 'manual' => [...$set, 'schedule' => ['kind' => 'manual']],
            'gone' => null, 'elsewhere' => [...$set, 'destinations' => [['id' => self::CLOUD, 'label' => 'Cloud', 'primary' => true]]],
        ];
        $work = $this->computer->refresh()->work;
        foreach ([[], ['moreRuns' => true], ['nextContactInSeconds' => null], ['sentAt' => 15]] as $weak) {
            foreach ($cases as $case => $changed) {
                $this->computer->refresh()->update(['work' => $work]);
                $this->travel(5)->minutes();
                $this->sets = array_values(array_filter([$changed]));
                $this->more = [...$weak, 'sentAt' => now()->addMinutes($weak['sentAt'] ?? 0)->toIso8601ZuluString()];
                $this->report();
                $this->news();
                // As it was, and nobody hears of it twice.
                $this->sets = $late;
                $this->more = ['sentAt' => now()->toIso8601ZuluString()];
                $this->report();
                $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.sets.0.overdue', []);
                $this->assertSame([], $this->news(), $case.json_encode($weak));
            }
        }

        $this->computer->refresh()->update(['work' => $work]);
        $this->sets[0]['nextDue'] = now()->addDay()->toIso8601ZuluString();
        $this->report();
        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.sets.0.overdue', []);
    }

    public function test_a_success_that_is_taken_back_leaves_the_work_overdue(): void
    {
        $this->makeOverdue();
        foreach ([['moreRuns' => true], []] as $more) {
            $this->run = 0;
            $this->startedAt = '2026-03-01T09:30:00Z';
            $this->more = [...$more, 'sentAt' => now()->toIso8601ZuluString()];
            $this->report(['failed']);
            $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.sets.0.overdue.0.destination', 'Office');
        }
        $this->assertSame([], $this->news());
    }

    public function test_nothing_becomes_overdue_during_a_run(): void
    {
        $this->report();
        $this->sets = $this->computer->refresh()->sets;
        $this->sets[0]['destinations'][1]['reachable'] = false;
        $this->hour(['success']);
        $this->hour();
        $this->sets[0]['running'] = true;
        $this->hour(['success']);
        $this->sets[0]['running'] = false;
        $this->sets[0]['destinations'][1]['reachable'] = true;
        $this->hour();
        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.sets.0.overdue', []);
        $this->assertSame([], $this->news());
    }

    public function test_overdue_work_that_is_only_remembered_starts_no_email(): void
    {
        $this->makeOverdue();
        // Someone turns these emails off and on again, which forgets what they were told.
        $this->computer->user->forceFill(['alert_backup_failed' => false])->save();
        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
        $this->computer->user->forceFill(['alert_backup_failed' => true])->save();

        foreach ([['moreRuns' => true], ['partialConfiguration' => true], ['nextContactInSeconds' => null], ['sentAt' => 15], ['sentAt' => -15]] as $weak) {
            $this->more = [...$weak, 'sentAt' => now()->addMinutes($weak['sentAt'] ?? 0)->toIso8601ZuluString()];
            $this->report();
            $this->assertSame([], $this->news(), json_encode($weak));
        }
        $this->sets[0]['running'] = true;
        $this->hour();
        $this->assertSame([], $this->news());
        $this->sets[0]['running'] = false;
        $this->hour();
        $this->assertCount(1, $this->news());
    }

    public function test_a_success_ends_overdue_work_also_in_a_report_that_says_too_little(): void
    {
        $this->makeOverdue();
        $this->wait(1);
        $this->startedAt = now()->toIso8601ZuluString();
        $this->more = ['sentAt' => $this->startedAt, 'moreRuns' => true];
        $this->report(['success']);

        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.sets.0.overdue', []);
        // The email waits until the computer has told everything, as before.
        $this->assertSame([], $this->news());
        $this->hour();
        $this->assertCount(1, $this->news());
        $this->assertMailSays('Solved:');
    }

    #[TestWith([12, []])]
    #[TestWith([0, ['moreRuns' => true]])]
    public function test_work_that_is_not_overdue_yet_starts_anew(int $gap, array $weak): void
    {
        $this->makeOverdue(hours: 1);
        $this->more = [...$weak, 'sentAt' => now()->toIso8601ZuluString()];
        $this->report();
        $this->wait($gap);
        $this->hour();
        $this->hour();
        $this->assertSame([], $this->news());
        $this->asOwner()->getJson('/api/v1/computers')->assertJsonPath('data.0.sets.0.overdue', []);
        $this->hour();
        $this->assertCount(1, $this->news());
    }

    public function test_an_overdue_copy_stays_overdue_until_there_is_one(): void
    {
        $this->report();
        $this->sets = $this->computer->refresh()->sets;
        $this->sets[0]['destinations'][1]['reachable'] = false;
        $this->hour(['success']);
        $this->hour(['success']);
        $this->hour(['success']);
        $this->assertCount(1, $this->news());
        $shows = fn (array $destinations) => $this->assertSame($destinations,
            array_column($this->asOwner()->getJson('/api/v1/computers')->json('data.0.sets.0.overdue'), 'destination'));
        $shows(['Cloud']);

        $this->wait(12);
        $this->hour(['success', null, 'backup', self::OFFICE, 'manual']);
        $shows(['Cloud']);
        $this->sets[0]['destinations'][1]['reachable'] = true;
        $this->hour();
        $shows(['Cloud']);
        $this->assertSame([], $this->news());

        $this->hour(['success', null, 'copy', self::CLOUD]);
        $shows([]);
        $this->assertCount(1, $this->news());
    }

    /** The last good backup was at 09:30, and the next was due at 11:00. */
    private function makeOverdue(int $hours = 2): void
    {
        $this->report(['success']);
        $this->sets = $this->computer->refresh()->sets;
        $this->sets[0]['nextDue'] = '2026-03-01T11:00:00Z';
        $this->report();
        for ($hour = 0; $hour < $hours; $hour++) {
            $this->hour();
        }
        $this->assertCount($hours === 2 ? 1 : 0, $this->news());
    }

    /** @param  array<int, string|null>  ...$runs */
    private function hour(array ...$runs): void
    {
        $this->wait(1);
        $this->startedAt = now()->toIso8601ZuluString();
        $this->more = ['sentAt' => $this->startedAt];
        $this->report(...$runs);
    }

    public function test_an_email_that_fails_is_tried_again_and_nothing_is_lost(): void
    {
        Exceptions::fake();
        $this->report(['failed'], ['failed']);
        $this->breakMail();
        $this->artisan('alerts:send')->assertSuccessful();
        $this->asOwner()->getJson('/api/v1/alerts')->assertJsonPath('data.emailProblem', 'failing');
        $this->assertNull(Alert::sole()->mailed_at);
        $this->getJson('/health')->assertOk();

        // At every run for an hour, and then once an hour. By then someone should know.
        foreach ([12, 1] as $tries) {
            $this->tries = 0;
            for ($minutes = 0; $minutes < 60; $minutes += 5) {
                $this->travel(5)->minutes();
                $this->artisan('alerts:send');
            }
            $this->assertSame($tries, $this->tries);
        }
        $this->getJson('/health')->assertServiceUnavailable();

        Mail::fake();
        $this->travel(61)->minutes();
        $this->assertCount(1, $this->news());
        $this->asOwner()->getJson('/api/v1/alerts')->assertJsonPath('data.emailProblem', null);
        $this->getJson('/health')->assertOk();
    }

    public function test_someone_without_a_mailbox_can_be_muted(): void
    {
        Exceptions::fake();
        $this->report(['failed'], ['failed']);
        $this->breakMail();
        $this->artisan('alerts:send');
        $this->travel(61)->minutes();
        $this->artisan('alerts:send');
        $this->getJson('/health')->assertServiceUnavailable();
        $this->artisan('alerts:mute')->expectsOutputToContain('sam@example.com since 2026-03-01 12:00:00 UTC')->assertSuccessful();

        $this->artisan('alerts:mute', ['email' => 'nobody@example.com'])->assertFailed();
        $this->getJson('/health')->assertServiceUnavailable();
        $this->artisan('alerts:mute', ['email' => 'Sam@example.com'])->assertSuccessful();
        $this->getJson('/health')->assertOk();
        $this->assertSame([], $this->news());
        $this->asOwner()->getJson('/api/v1/alerts')->assertJsonPath('data.choices.backupFailed', false);
    }

    public function test_a_run_that_takes_too_long_leaves_the_rest_for_the_next(): void
    {
        Exceptions::fake();
        $this->report(['failed'], ['failed']);
        Computer::factory()->create(['created_at' => now()->subDays(9)]);
        $sent = 0;
        $timeout = null;
        $this->mailServer(function () use (&$sent, &$timeout): void {
            $sent++;
            $timeout = config('mail.mailers.smtp.timeout');
            $this->travel(11)->minutes();
        });

        $this->artisan('alerts:send')->assertFailed();
        $this->assertSame(1, $sent);
        // One that is slow to confirm must not get it again.
        $this->assertSame(120, $timeout);
        $this->artisan('alerts:send')->assertSuccessful();
        $this->assertSame(2, $sent);
    }

    public function test_a_problem_that_ended_before_anyone_heard_of_it_is_no_news(): void
    {
        Exceptions::fake();
        $this->report(['failed'], ['failed']);
        $this->breakMail();
        $this->artisan('alerts:send');
        Mail::fake();
        $this->report(['success']);

        $this->assertSame([], $this->news());
        $this->assertDatabaseCount('alerts', 0);
        $this->asOwner()->getJson('/api/v1/alerts')->assertJsonPath('data.emailProblem', null);
    }

    public function test_a_problem_that_comes_back_before_its_end_was_told_says_nothing(): void
    {
        Exceptions::fake();
        $this->report(['failed'], ['failed']);
        $this->news();
        $this->report(['success']);
        $this->breakMail();
        $this->artisan('alerts:send');
        $this->assertNotNull(Alert::sole()->solved_at);
        Mail::fake();
        // Once is enough: nobody was told that it worked in between.
        $this->report(['failed']);

        $this->assertSame([], $this->news());
        $this->assertNull(Alert::sole()->solved_at);
    }

    public function test_one_person_who_cannot_be_reached_does_not_hold_up_another(): void
    {
        Exceptions::fake();
        $this->report(['failed'], ['failed']);
        $other = Computer::factory()->create(['name' => 'other', 'created_at' => now()->subDays(9)]);
        $told = [];
        $this->mailServer(function (Email $message) use (&$told): void {
            $address = $message->getTo()[0]->getAddress();
            throw_if($address === 'sam@example.com', 'no such mailbox');
            $told[] = $address;
        });

        $this->artisan('alerts:send')->assertSuccessful();
        $this->assertSame([$other->user->email], $told);
    }

    public function test_two_at_once_send_one_email(): void
    {
        $this->report(['failed'], ['failed']);
        $lock = Cache::lock('alerts:send', 900);
        $lock->get();
        $this->assertSame([], $this->news());
        $lock->release();
        $this->assertCount(1, $this->news());
        // And the lock is free again.
        $this->assertTrue(Cache::lock('alerts:send', 900)->get());
    }

    public function test_the_health_address_is_fine_only_while_someone_looks(): void
    {
        $this->getJson('/health')->assertServiceUnavailable()->assertExactJson(['status' => 'failing']);

        $this->artisan('alerts:send');
        $answer = $this->get('/health')->assertOk()->assertExactJson(['status' => 'ok']);
        $this->assertSame([], $answer->headers->getCookies());

        $this->travel(39)->minutes();
        $this->get('/health')->assertOk();
        $this->travel(2)->minutes();
        $this->get('/health')->assertServiceUnavailable();
    }

    public function test_a_clock_that_was_once_wrong_blocks_nothing(): void
    {
        $this->travel(300)->days();
        $this->artisan('alerts:send');
        $this->travel(-300)->days();
        $this->get('/health')->assertServiceUnavailable();

        $this->report();
        $this->assertSame([], $this->news());
        $this->get('/health')->assertOk();
        $this->wait(74);
        $this->assertSame(['sams-laptop: no contact for 3 days'], $this->news());
    }

    public function test_a_look_that_fails_is_not_fine_and_the_others_go_on(): void
    {
        Exceptions::fake();
        $this->report(['failed'], ['failed']);
        $broken = Computer::factory()->create();
        DB::table('computers')->where('id', $broken->id)->update(['sets' => '[1]']);

        $this->artisan('alerts:send')->assertFailed();
        Mail::assertSentCount(1);
        $this->get('/health')->assertServiceUnavailable();
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('noMail')]
    public function test_without_mail_settings_nothing_counts_as_sent(array $settings): void
    {
        config($settings);
        $this->report(['failed'], ['failed']);
        $this->artisan('alerts:send')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertNull(Alert::sole()->mailed_at);
        $this->get('/health')->assertServiceUnavailable();
        // The web server can have other settings than the scheduler. Then nothing goes out either.
        config(['mail.default' => 'smtp']);
        $this->get('/health')->assertServiceUnavailable();
        config($settings);
        $this->assertDescribed($this->asOwner()->getJson('/api/v1/alerts')->assertJsonPath('data.emailProblem', 'not_set_up'), 'get', '/api/v1/alerts');
        $this->assertDescribed($this->postJson('/api/v1/alerts/test')->assertServiceUnavailable(), 'post', '/api/v1/alerts/test');
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function noMail(): array
    {
        return [
            'a log file' => [['mail.default' => 'log']],
            'a log file when the mail server fails' => [['mail.default' => 'failover', 'mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['smtp', 'log']]]],
            'a name without settings' => [['mail.default' => 'typo']],
        ];
    }

    public function test_the_choices_are_the_persons_own(): void
    {
        $answer = $this->asOwner()->getJson('/api/v1/alerts')->assertOk()->assertExactJson(['data' => [
            'email' => 'sam@example.com',
            'emailProblem' => null,
            'choices' => ['backupFailed' => true, 'silent' => true, 'damaged' => true, 'silentAfterDays' => 3],
        ]]);
        $this->assertDescribed($answer, 'get', '/api/v1/alerts');

        $choices = ['backupFailed' => false, 'silent' => true, 'damaged' => false, 'silentAfterDays' => 7];
        $this->assertDescribed($this->putJson('/api/v1/alerts', $choices)->assertNoContent(), 'put', '/api/v1/alerts');
        $this->asOwner()->getJson('/api/v1/alerts')->assertJsonPath('data.choices', $choices);
        $this->actingAs(User::factory()->create()->refresh())->getJson('/api/v1/alerts')->assertJsonPath('data.choices.backupFailed', true);

        foreach ([['silent' => null], ['silentAfterDays' => 2], ['silentAfterDays' => '3'], ['damaged' => 'yes']] as $wrong) {
            $this->assertDescribed($this->asOwner()->putJson('/api/v1/alerts', [...$choices, ...$wrong])->assertUnprocessable(), 'put', '/api/v1/alerts');
        }
    }

    public function test_a_test_email_goes_to_ones_own_address(): void
    {
        $answer = $this->asOwner()->postJson('/api/v1/alerts/test', ['email' => 'someone@example.com'])->assertNoContent();
        $this->assertDescribed($answer, 'post', '/api/v1/alerts/test');
        Mail::assertSent(TestMail::class, fn (TestMail $mail): bool => $mail->hasTo('sam@example.com') && count($mail->to) === 1);
        $this->assertStringContainsString('http://localhost/alerts', (new TestMail)->render());

        // It arrived, so alerts that wait are tried again at once.
        $this->computer->user()->sole()->forceFill(['alert_email_failing_since' => now()->subDay(), 'alert_email_tried_at' => now()])->save();
        $this->asOwner()->postJson('/api/v1/alerts/test')->assertNoContent();
        $this->asOwner()->getJson('/api/v1/alerts')->assertJsonPath('data.emailProblem', null);

        Exceptions::fake();
        $this->breakMail();
        $this->assertDescribed($this->postJson('/api/v1/alerts/test')->assertServiceUnavailable(), 'post', '/api/v1/alerts/test');
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/v1/alerts/test');
        }
        $this->assertDescribed($this->postJson('/api/v1/alerts/test')->assertTooManyRequests(), 'post', '/api/v1/alerts/test');
    }

    public function test_only_the_owner_can_change_a_computer(): void
    {
        $address = '/api/v1/computers/'.$this->computer->id;
        $this->assertDescribed($this->patchJson($address, ['silentAfterDays' => 30])->assertUnauthorized(), 'patch', '/api/v1/computers/{id}');
        foreach (['getJson', 'putJson'] as $method) {
            $this->$method('/api/v1/alerts')->assertUnauthorized();
        }
        $this->postJson('/api/v1/alerts/test')->assertUnauthorized();

        $this->actingAs(User::factory()->create());
        $this->assertDescribed($this->patchJson($address, ['silentAfterDays' => 30])->assertNotFound(), 'patch', '/api/v1/computers/{id}');
        $this->assertNull($this->computer->refresh()->silent_after_days);
    }

    private string $name = 'sams-laptop';

    /** @var list<array<string, mixed>>|null */
    private ?array $sets = null;

    /** @var array<string, mixed> */
    private array $more = [];

    private int $tries = 0;

    private string $startedAt = '2026-03-01T09:30:00Z';

    /** A check-in. Each run is a status, and then a problem, a kind and a destination if they matter. */
    private function report(array ...$runs): void
    {
        $this->withToken(self::KEY)->postJson('/api/computer/v1/check-ins', [
            'sentAt' => '2026-03-01T12:00:00Z',
            'nextContactInSeconds' => 3600,
            'name' => $this->name,
            'platform' => 'linux',
            'version' => '0.1.7',
            'needsAttention' => false,
            'sets' => $this->sets ?? [[
                'id' => self::SET, 'name' => 'Documents', 'schedule' => ['kind' => 'daily', 'hour' => 1, 'minute' => 0],
                'needsAttention' => false, 'running' => false,
                'destinations' => [['id' => self::OFFICE, 'label' => 'Office', 'primary' => true], ['id' => self::CLOUD, 'label' => 'Cloud', 'primary' => false]],
            ]],
            'runs' => array_map(fn (array $run): array => [
                'id' => 'run-'.++$this->run, 'groupId' => 'run', 'kind' => $run[2] ?? 'backup', 'setId' => self::SET,
                'destinationId' => $run[3] ?? self::OFFICE, 'status' => $run[0], 'trigger' => $run[4] ?? 'scheduled',
                'startedAt' => $this->startedAt, 'problem' => $run[1] ?? null,
            ], array_values($runs)),
            ...$this->more,
        ])->assertNoContent();
        $this->assertRequestDescribed('post', '/api/computer/v1/check-ins');
        $this->withoutToken();
    }

    /**
     * Looks for problems once.
     *
     * @return list<string> what the new email says, by title
     */
    private function news(): array
    {
        Mail::fake();
        $this->artisan('alerts:send');
        $this->assertLessThanOrEqual(1, Mail::sent(AlertsMail::class)->count());

        return $this->mail() === null ? [] : array_column($this->mail()->content()->with['entries'], 0);
    }

    private function mail(): ?AlertsMail
    {
        return Mail::sent(AlertsMail::class)->first();
    }

    private function assertMailSays(string $text): void
    {
        $this->assertStringContainsString($text, view('mail.alerts', $this->mail()->content()->with)->render());
    }

    /** Time passes, and the scheduler does its work. */
    private function wait(int $hours): void
    {
        for ($i = 0; $i < $hours * 2; $i++) {
            $this->travel(30)->minutes();
            DB::table('alert_watch')->update(['looked_at' => now()]);
        }
    }

    private function breakMail(): void
    {
        $this->mailServer(function (): never {
            $this->tries++;
            throw new RuntimeException('no connection');
        });
    }

    /** One that gets the finished messages, as a real one would. */
    private function mailServer(Closure $receive): void
    {
        $mail = new MailManager($this->app);
        $mail->extend('smtp', fn () => new class($receive) extends AbstractTransport
        {
            public function __construct(private Closure $receive)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                ($this->receive)($message->getOriginalMessage());
            }

            public function __toString(): string
            {
                return 'test';
            }
        });
        Mail::swap($mail);
    }

    /** @param  array<string, mixed>  $changes */
    private function choose(array $changes): void
    {
        $now = $this->asOwner()->getJson('/api/v1/alerts')->json('data.choices');
        $this->asOwner()->putJson('/api/v1/alerts', [...$now, ...$changes])->assertNoContent();
    }

    private function asOwner(): static
    {
        return $this->withoutToken()->actingAs($this->computer->user()->sole());
    }
}
