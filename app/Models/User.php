<?php

namespace App\Models;

use App\People\Invitations;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/** A person who may sign in, until CloseAccount deletes them. auth-manager holds every credential. */
#[Fillable(['name', 'email', 'email_verified_at'])]
#[Hidden(['remember_token', 'oauth_provider', 'oauth_subject'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'is_manager' => 'boolean',
            'alert_backup_failed' => 'boolean',
            'alert_silent' => 'boolean',
            'alert_damaged' => 'boolean',
            'silent_after_days' => 'integer',
            'alert_email_failing_since' => 'immutable_datetime',
            'alert_email_tried_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        // Only a sign-in binds an account to auth-manager.
        static::created(function (User $person): void {
            if ($person->oauth_subject !== null) {
                Invitations::joined($person);
            }
        });
        // Someone who is here already may get an address that was invited.
        static::updated(function (User $person): void {
            if ($person->wasChanged('email')) {
                Invitation::where('email', strtolower($person->email))->delete();
            }
        });
    }

    /** @return HasMany<Computer, $this> */
    public function computers(): HasMany
    {
        return $this->hasMany(Computer::class);
    }
}
