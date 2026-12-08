<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Settings of the whole platform, kept by the super-admin (not per organization): today the national minimum wage. */
final class PlatformSettings
{
    public const MINIMUM_WAGE = 'minimum_wage_minor';

    public static function get(string $key, mixed $default = null): mixed
    {
        $row = DB::table('platform_settings')->where('key', $key)->value('value');

        return $row === null ? $default : json_decode($row, true);
    }

    public static function set(string $key, mixed $value): void
    {
        DB::table('platform_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);
    }

    public static function forget(string $key): void
    {
        DB::table('platform_settings')->where('key', $key)->delete();
    }

    /** The national minimum wage in minor units, or null when the platform admin has not set it. */
    public static function minimumWageMinor(): ?int
    {
        $value = self::get(self::MINIMUM_WAGE);

        return $value === null ? null : (int) $value;
    }
}
