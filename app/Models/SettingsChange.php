<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What someone asked a computer to change about one of its backup sets. The computer decides, and says how it ended. */
#[Unguarded]
class SettingsChange extends Model
{
    use Prunable;

    public const string OPEN = 'open';

    /** The computer has it, and someone there has to say yes. */
    public const string WAITING = 'waiting';

    public const string APPLIED = 'applied';

    public const string REFUSED = 'refused';

    /** Taken back, or replaced by a later one. */
    public const string WITHDRAWN = 'withdrawn';

    /** The computer may still apply these. */
    public const array UNANSWERED = [self::OPEN, self::WAITING];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['wanted' => 'array', 'asked_at' => 'immutable_datetime', 'answered_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Computer, $this> */
    public function computer(): BelongsTo
    {
        return $this->belongsTo(Computer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function asker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by')->withTrashed();
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::UNANSWERED, true);
    }

    /** @return Builder<self> The folders in it are nobody's business for longer than this. */
    public function prunable(): Builder
    {
        return self::where('asked_at', '<', now()->subDays(90));
    }
}
