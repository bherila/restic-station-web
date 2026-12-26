<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A problem that is there now, or that ended and whose owner doesn't know yet. Only `alerts:send`
 * changes these.
 */
#[Unguarded]
class Alert extends Model
{
    public const string BACKUP = 'backup';

    /** A copy of a backup to one of the set's other destinations. */
    public const string COPY = 'copy';

    public const string LATE_BACKUP = 'late_backup';

    public const string LATE_COPY = 'late_copy';

    public const string DAMAGED = 'damaged';

    public const string SILENT = 'silent';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['success_at' => 'immutable_datetime', 'mailed_at' => 'immutable_datetime', 'solved_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Computer, $this> */
    public function computer(): BelongsTo
    {
        return $this->belongsTo(Computer::class);
    }
}
