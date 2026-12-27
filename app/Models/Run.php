<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/** One finished backup, copy, check or cleanup, as a computer reported it. */
#[Unguarded]
class Run extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['listed_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime'];
    }
}
