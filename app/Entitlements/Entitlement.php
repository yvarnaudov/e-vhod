<?php

namespace App\Entitlements;

/**
 * Registry of every entitlement key the code knows about.
 * Features are booleans, limits are integers where null means "unlimited".
 * A key missing from both the plan and the tenant overrides falls back to the registry default
 * (features on, limits unlimited), so adding a new key never locks anyone out by accident.
 */
final class Entitlement
{
    // Limits
    public const MAX_BUILDINGS = 'max_buildings';

    public const MAX_UNITS = 'max_units';

    public const MAX_MEMBERS = 'max_members';

    public const MAX_PORTAL_USERS = 'max_portal_users';

    public const STORAGE_MB = 'storage_mb';

    // Features
    public const REPORTS_PDF = 'feature.reports_pdf';

    public const PORTAL = 'feature.portal';

    public const CSV_IMPORT = 'feature.csv_import';

    public const ASSEMBLIES = 'feature.assemblies';

    public const CAMPAIGNS = 'feature.campaigns';

    public const AUDIT_LOG = 'feature.audit_log';

    public const EMAIL_NOTIFICATIONS = 'feature.email_notifications';

    public const API = 'feature.api';

    /** @return list<string> */
    public static function limits(): array
    {
        return [self::MAX_BUILDINGS, self::MAX_UNITS, self::MAX_MEMBERS, self::MAX_PORTAL_USERS, self::STORAGE_MB];
    }

    /** @return list<string> */
    public static function features(): array
    {
        return [
            self::REPORTS_PDF, self::PORTAL, self::CSV_IMPORT, self::ASSEMBLIES, self::CAMPAIGNS,
            self::AUDIT_LOG, self::EMAIL_NOTIFICATIONS, self::API,
        ];
    }

    /** @return list<string> */
    public static function all(): array
    {
        return [...self::limits(), ...self::features()];
    }

    public static function isLimit(string $key): bool
    {
        return in_array($key, self::limits(), true);
    }

    public static function isFeature(string $key): bool
    {
        return in_array($key, self::features(), true);
    }

    public static function label(string $key): string
    {
        return __('entitlements.keys.'.$key);
    }

    /** Converts raw user input (admin form) into the stored value; null = unlimited for limits. */
    public static function normalize(string $key, mixed $value): bool|int|null
    {
        if (self::isFeature($key)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return ($value === null || $value === '') ? null : max(0, (int) $value);
    }
}
