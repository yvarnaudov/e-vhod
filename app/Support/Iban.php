<?php

namespace App\Support;

/** IBAN checks: structure, country length (Bulgaria strict) and the mod-97 checksum. */
final class Iban
{
    public static function normalize(?string $iban): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', (string) $iban));
    }

    public static function isValid(?string $iban): bool
    {
        $iban = self::normalize($iban);

        if (! preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }

        if (str_starts_with($iban, 'BG') && ! preg_match('/^BG\d{2}[A-Z]{4}\d{4}\d{2}[A-Z0-9]{8}$/', $iban)) {
            return false;
        }

        $rearranged = substr($iban, 4).substr($iban, 0, 4);
        $numeric = '';
        foreach (str_split($rearranged) as $ch) {
            $numeric .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
        }

        $remainder = 0;
        foreach (str_split($numeric, 7) as $chunk) {
            $remainder = (int) ($remainder.$chunk) % 97;
        }

        return $remainder === 1;
    }

    /** "BG18 RZBB 9155 0123 4567 89" for display. */
    public static function format(string $iban): string
    {
        return trim(chunk_split(self::normalize($iban), 4, ' '));
    }

    /** Builds a valid IBAN for the given country and basic account number (used by seeders and tests). */
    public static function make(string $country, string $bban): string
    {
        $rearranged = $bban.$country.'00';
        $numeric = '';
        foreach (str_split($rearranged) as $ch) {
            $numeric .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
        }

        $remainder = 0;
        foreach (str_split($numeric, 7) as $chunk) {
            $remainder = (int) ($remainder.$chunk) % 97;
        }

        return $country.str_pad((string) (98 - $remainder), 2, '0', STR_PAD_LEFT).$bban;
    }
}
