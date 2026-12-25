<?php

namespace App\Models;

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

    /** Longer than a night or a weekend, so a sleeping laptop is not an alarm. */
    private const int SILENT_AFTER_DAYS = 3;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'immutable_datetime',
            'next_contact_by' => 'immutable_datetime',
            'disconnected_at' => 'immutable_datetime',
            'needs_attention' => 'boolean',
            'sets' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Run, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(Run::class);
    }

    /** "silent" and "new" are states of their own: neither may read as success. */
    public function state(): string
    {
        return match (true) {
            $this->disconnected_at !== null => 'disconnected',
            $this->last_seen_at === null => 'new',
            ($this->next_contact_by ?? $this->last_seen_at)->addDays(self::SILENT_AFTER_DAYS)->isPast() => 'silent',
            default => 'connected',
        };
    }

    public function disconnect(): void
    {
        if ($this->disconnected_at === null) {
            $this->update(['key_hash' => null, 'disconnected_at' => now()]);
        }
    }
}
