<?php

namespace App\Domain\Epay;

use App\Models\Unit;

/**
 * The number an owner types at an EasyPay desk to pay for a unit (ePay calls it IDN / абонатен номер).
 *
 * Six digits: no leading zero (a desk or an app may drop it), five random ones and a Luhn check digit, so a mistyped
 * number almost never lands on another apartment. Random, not the apartment number: the check "how much is owed on
 * this number" must not be guessable one flat after another. Unique inside a building (one ePay merchant = one building).
 */
final class PaymentCode
{
    public static function random(): string
    {
        $payload = (string) random_int(1, 9).str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);

        return $payload.self::checkDigit($payload);
    }

    public static function isValid(string $code): bool
    {
        return preg_match('/^[1-9]\d{5}$/', $code) === 1 && self::checkDigit(substr($code, 0, -1)) === (int) substr($code, -1);
    }

    /** A code no unit of this building (even a deleted one) holds. */
    public static function uniqueFor(string $buildingId): string
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $code = self::random();

            if (! Unit::withoutGlobalScopes()->withTrashed()->where('building_id', $buildingId)->where('payment_code', $code)->exists()) {
                return $code;
            }
        }

        throw new \RuntimeException('Could not find a free payment code for the building.');
    }

    /** Luhn check digit for the digits that come before it. */
    private static function checkDigit(string $payload): int
    {
        $sum = 0;
        $double = true;

        for ($i = strlen($payload) - 1; $i >= 0; $i--) {
            $digit = (int) $payload[$i];

            if ($double) {
                $digit *= 2;
                $digit -= $digit > 9 ? 9 : 0;
            }

            $sum += $digit;
            $double = ! $double;
        }

        return (10 - $sum % 10) % 10;
    }
}
