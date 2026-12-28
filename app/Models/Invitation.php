<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone who was invited and hasn't signed in yet. The invitation itself, and its link, are auth-manager's. */
#[Unguarded]
class Invitation extends Model
{
    use Prunable;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['invitation_id' => 'integer', 'expires_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** @return Builder<self> An address that nobody used stays for a month, to invite them again. */
    public function prunable(): Builder
    {
        return self::where('expires_at', '<', now()->subDays(30));
    }
}
