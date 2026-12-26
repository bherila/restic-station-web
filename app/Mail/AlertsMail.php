<?php

namespace App\Mail;

use App\Models\Alert;
use App\Models\Computer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/** Problems that started and problems that ended, for one person. */
final class AlertsMail extends PlainMail
{
    /** The words in docs/computer-api.yaml. Any other gets no reason. */
    private const array REASONS = [
        'storage_full' => 'The storage is full.',
        'destination_offline' => 'The destination couldn’t be reached.',
        'password_missing' => 'The repository password is missing on the computer.',
        'password_unreadable' => 'The repository password couldn’t be read on the computer.',
        'password_wrong' => 'The repository password is wrong.',
        'repository_locked' => 'The repository is locked.',
        'repository_missing' => 'There is no repository at the destination.',
        'interrupted' => 'It was interrupted.',
    ];

    /**
     * @param  Collection<int, Alert>  $started  with their computers
     * @param  Collection<int, Alert>  $solved  with their computers
     */
    public function __construct(private readonly Collection $started, private readonly Collection $solved) {}

    public function envelope(): Envelope
    {
        $entries = $this->entries();

        return new Envelope(subject: count($entries) === 1 ? Str::limit($entries[0][0], 150) : 'Restic Station: '.implode(', ', array_filter([
            $this->started->isEmpty() ? '' : $this->started->count().' '.Str::plural('problem', $this->started->count()),
            $this->solved->isEmpty() ? '' : $this->solved->count().' solved',
        ])));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.alerts', with: ['entries' => $this->entries(), 'started' => $this->started->isNotEmpty()]);
    }

    /** @return list<array{string, string}> a title and a text for each */
    private function entries(): array
    {
        return [...$this->started->map(self::started(...)), ...$this->solved->map(self::solved(...))];
    }

    /** @return array{string, string} */
    private static function started(Alert $alert): array
    {
        [$computer, $set, $destination] = self::names($alert);
        $reason = self::REASONS[$alert->problem] ?? 'Open Restic Station on that computer to see why.';
        $seen = $alert->computer->last_seen_at;
        $last = $alert->success_at === null ? 'No success reported.' : 'Last success on '.self::date($alert->success_at).'.';

        return match ($alert->kind) {
            Alert::LATE_BACKUP => ["$computer: “{$set}” is overdue", "Backup to $destination is overdue. $last Check the backup schedule on this computer."],
            Alert::LATE_COPY => ["$computer: “{$set}” has an overdue copy", "Copy to $destination is overdue. $last The destination was unreachable through multiple scheduled backups."],
            Alert::BACKUP => ["$computer: “{$set}” isn’t being backed up", "Two backups in a row to $destination failed. $reason"],
            Alert::COPY => ["$computer: “{$set}” isn’t being copied to $destination", "Two copies in a row failed. $reason"],
            Alert::DAMAGED => ["$computer: a check found a problem in the backups of “{$set}”",
                "The repository at $destination has errors. Some backups in it may be damaged, or a part of it couldn’t be read, for example because the connection was lost. "
                .'Open Restic Station on that computer to see the log of the check.'],
            default => $seen === null
                ? ["$computer: no report yet", 'It was connected on '.self::date($alert->computer->created_at).' and hasn’t reported since.']
                : ["$computer: no contact for ".self::days($seen), 'The last contact was on '.self::date($seen)
                    .'. The computer may just be switched off, but this can also mean that its backups have stopped.'],
        };
    }

    /** @return array{string, string} */
    private static function solved(Alert $alert): array
    {
        [$computer, $set, $destination] = self::names($alert);

        return match ($alert->kind) {
            Alert::LATE_BACKUP, Alert::BACKUP => ["Solved: $computer backs up “{$set}” again", ''],
            Alert::LATE_COPY, Alert::COPY => ["Solved: $computer copies “{$set}” to $destination again", ''],
            Alert::DAMAGED => ["Solved: the last check of “{$set}” on $computer found no errors", "It checked the repository at $destination."],
            default => ["Solved: $computer is in contact again", 'This only means that it reports again. The page below shows how its backups are doing.'],
        };
    }

    /** @return array{string, string, string} */
    private static function names(Alert $alert): array
    {
        $find = fn (?array $list, string $id): array => collect($list)->first(fn (array $one): bool => strtolower($one['id']) === $id, []);
        $set = $find($alert->computer->sets, $alert->set_id);
        $destination = $find($set['destinations'] ?? [], $alert->destination_id);

        return array_map(self::plain(...), [
            $alert->computer->name, $set['name'] ?? 'a backup set', $destination['label'] ?? 'a destination',
        ]);
    }

    /** On one line, and without characters that change how the text around them looks. */
    private static function plain(string $name): string
    {
        $name = trim(preg_replace('/[\p{Cc}\p{Cf}\p{Z}]+/u', ' ', $name));

        return $name === '' ? 'Unnamed' : Str::limit($name, 60);
    }

    private static function date(\DateTimeInterface $time): string
    {
        return $time->format('j F Y \a\t H:i \U\T\C');
    }

    private static function days(\DateTimeInterface $time): string
    {
        $days = (int) now()->diffInDays($time, absolute: true);

        return $days.' '.Str::plural('day', $days);
    }
}
