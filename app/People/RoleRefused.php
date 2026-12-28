<?php

namespace App\People;

use RuntimeException;

/** A change of roles that can't be made. Nothing was changed. */
final class RoleRefused extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
