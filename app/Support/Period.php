<?php

namespace App\Support;

/** A charge period is kept as "2026-12" (it sorts and filters); people read it the Bulgarian way, "12.2026". */
final class Period
{
    public static function label(?string $period): ?string
    {
        return $period !== null && preg_match('/^(\d{4})-(\d{2})$/', $period, $m) ? "{$m[2]}.{$m[1]}" : $period;
    }
}
