<?php

namespace App\Support;

use InvalidArgumentException;

/** Money is always an integer number of minor units (eurocents). Never floats. */
final class Money
{
    /** "12,5" / "12.50" / "1 234.5" -> 1250. Max 2 decimals. */
    public static function parse(string|int|float|null $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $value = str_replace([' ', "\u{00A0}"], '', (string) $value);
        $value = str_replace(',', '.', $value);

        if (! preg_match('/^(-)?(\d{1,12})(?:\.(\d{1,2}))?$/', $value, $m)) {
            throw new InvalidArgumentException("Invalid money amount [{$value}].");
        }

        $minor = ((int) $m[2]) * 100 + (int) str_pad($m[3] ?? '0', 2, '0');

        return $m[1] === '-' ? -$minor : $minor;
    }

    /** 1250 -> "12.50" */
    public static function format(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Validation helper: does the input look like a parsable amount? */
    public static function isValid(mixed $value): bool
    {
        try {
            self::parse(is_scalar($value) ? $value : null);

            return $value !== null && $value !== '';
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
