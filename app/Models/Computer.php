<?php

namespace App\Models;

use App\Computers\Settings;
use Database\Factories\ComputerFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A computer someone connected. Disconnecting it ends its access and keeps its history. */
#[Unguarded]
#[Hidden(['key_hash'])]
class Computer extends Model
{
    /** @use HasFactory<ComputerFactory> */
    use HasFactory, HasUuids;

    /** What a person can choose from. The usual 3 is longer than a night or a weekend, when a laptop sleeps. */
    public const array SILENT_AFTER_DAYS = [1, 3, 7, 14, 30];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'next_contact_by' => 'immutable_datetime',
            'disconnected_at' => 'immutable_datetime',
            'needs_attention' => 'boolean',
            'silent_after_days' => 'integer',
            'partial_configuration' => 'boolean',
            'remote_changes' => 'boolean',
            'more_runs' => 'boolean',
            'sets' => 'array',
            'work' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> also when the account was deleted, even while a page is being put together */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return HasMany<Run, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(Run::class);
    }

    /** @return HasMany<Alert, $this> */
    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    /**
     * Whether it is days late for the contact it promised, by our clock. That includes a computer that
     * never reported after someone connected it.
     */
    public function isOverdue(): bool
    {
        return ($this->next_contact_by ?? $this->last_seen_at ?? $this->created_at)
            ->addDays($this->silent_after_days ?? $this->user->silent_after_days)->isPast();
    }

    /** "silent" and "new" are states of their own: neither may read as success. */
    public function state(): string
    {
        return match (true) {
            $this->disconnected_at !== null => 'disconnected',
            $this->last_seen_at === null => 'new',
            ($this->next_contact_by ?? $this->last_seen_at->addDay())->isPast() => 'silent',
            default => 'connected',
        };
    }

    /** @return array<string, string> what its sets ("set id") and their destinations ("set id destination id") are called */
    public function names(): array
    {
        $names = [];
        foreach ($this->sets ?? [] as $set) {
            $id = strtolower($set['id']);
            $names[$id] = $set['name'];
            foreach ($set['destinations'] as $destination) {
                $names[$id.' '.strtolower($destination['id'])] = $destination['label'];
            }
        }

        return $names;
    }

    /** @return array{id: int, name: string}|null null for the viewer's own. The name of a deleted account is empty. */
    public function ownerFor(User $viewer): ?array
    {
        return $this->user_id === $viewer->id ? null : ['id' => $this->user_id, 'name' => $this->user->name];
    }

    /** What a computer with this id is now, for a change of it. Its owner is locked first, as everywhere: a line of the log refers to them. */
    public static function locked(self $computer): ?self
    {
        User::withTrashed()->whereKey($computer->user_id)->lockForUpdate()->first();

        return self::whereKey($computer->id)->lockForUpdate()->first();
    }

    /** @return bool whether it was still connected */
    public function disconnect(): bool
    {
        if ($this->disconnected_at !== null) {
            return false;
        }
        Settings::turnedOff($this);

        return $this->update(['key_hash' => null, 'disconnected_at' => now()]);
    }
}
