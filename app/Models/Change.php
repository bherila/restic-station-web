<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who changed what: a line of the log. Never edited, and names people by id, so a deleted account leaves no name. */
#[Unguarded]
class Change extends Model
{
    public const string MANAGER = 'manager';

    public const string NOT_MANAGER = 'not_manager';

    public const string LOOKED_AFTER = 'looked_after';

    public const string NOT_LOOKED_AFTER = 'not_looked_after';

    public const string CONNECTED = 'connected';

    public const string DISCONNECTED = 'disconnected';

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['made_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function carer(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public static function note(string $what, ?User $by, User $person, ?User $carer = null, ?string $computer = null): void
    {
        self::create(['made_by' => $by?->id, 'person_id' => $person->id, 'carer_id' => $carer?->id, 'what' => $what,
            'computer' => $computer, 'made_at' => now()]);
    }
}
