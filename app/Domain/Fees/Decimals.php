<?php

namespace App\Domain\Fees;

/** String-based decimal -> scaled integer conversion (no float drift). */
final class Decimals
{
    /** "65.50" with scale 2 -> 6550; "1.234567" with scale 6 -> 1234567. Extra digits are rounded half-up. */
    public static function toScaledInt(string|int|float|null $value, int $scale): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $value = (string) $value;
        if (preg_match('/e/i', $value)) {
            $value = number_format((float) $value, $scale + 2, '.', '');
        }

        $negative = str_starts_with($value, '-');
        $value = ltrim($value, '+-');
        [$int, $frac] = array_pad(explode('.', $value, 2), 2, '');

        $roundUp = strlen($frac) > $scale && (int) $frac[$scale] >= 5;
        $scaled = ((int) ($int === '' ? '0' : $int)) * (10 ** $scale) + (int) str_pad(substr($frac, 0, $scale), $scale, '0');
        $scaled += $roundUp ? 1 : 0;

        return $negative ? -$scaled : $scaled;
    }
}
