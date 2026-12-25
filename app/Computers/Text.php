<?php

namespace App\Computers;

/** Names as a computer sends them. A blank or very long one must never stop its reports. */
final class Text
{
    public static function name(?string $name, int $most = 200): string
    {
        return blank($name) ? 'Unnamed' : mb_substr($name, 0, $most);
    }
}
