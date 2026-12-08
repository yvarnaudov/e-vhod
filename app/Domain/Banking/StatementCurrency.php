<?php

namespace App\Domain\Banking;

use InvalidArgumentException;

/** Statement amounts in another currency than the account's: only the fixed BGN/EUR rate is supported. */
final class StatementCurrency
{
    public const BGN_PER_EUR = 1.95583;

    /** @throws InvalidArgumentException for any other pair */
    public static function toAccount(int $minor, string $from, string $accountCurrency): int
    {
        return match (true) {
            $from === $accountCurrency => $minor,
            $from === 'BGN' && $accountCurrency === 'EUR' => (int) round($minor / self::BGN_PER_EUR),
            $from === 'EUR' && $accountCurrency === 'BGN' => (int) round($minor * self::BGN_PER_EUR),
            default => throw new InvalidArgumentException(__('bank.errors.currency', ['currency' => $from])),
        };
    }
}
