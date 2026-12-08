<?php

namespace App\Domain\Epay;

/**
 * The signature of an ePay Billing request: HMAC-SHA1 (hex) with the merchant's secret over every incoming parameter
 * except CHECKSUM itself, sorted by name, each written as NAME+value followed by a newline.
 *
 * Verified against the six signed example URLs of https://kb.epay.bg/bg/billing/protocol/ (see EpayChecksumTest).
 */
final class Checksum
{
    /** @param array<string, mixed> $params */
    public static function sign(array $params, string $secret): string
    {
        unset($params['CHECKSUM']);
        ksort($params, SORT_STRING);

        $data = '';
        foreach ($params as $name => $value) {
            $data .= $name.$value."\n";
        }

        return hash_hmac('sha1', $data, $secret);
    }

    /** @param array<string, mixed> $params */
    public static function isValid(array $params, string $secret): bool
    {
        $given = $params['CHECKSUM'] ?? null;

        // An array value (?IDN[]=x) is never a legitimate ePay request.
        if (! is_string($given) || $given === '' || collect($params)->contains(fn ($v) => ! is_string($v))) {
            return false;
        }

        return hash_equals(self::sign($params, $secret), strtolower($given));
    }
}
