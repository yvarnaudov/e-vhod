<?php

namespace App\Enums;

use App\Models\Tenant;
use App\Models\User;

/** Who in an organization must sign in with a second factor (`tenants.settings.two_factor`). */
enum TwoFactorPolicy: string
{
    /** Nobody is made to; anyone may switch it on in their profile. */
    case Off = 'off';
    /** Members with rights in the organization (not owners and residents, who only have the portal). */
    case Staff = 'staff';
    /** Everyone, owners and residents included. */
    case All = 'all';

    public function label(): string
    {
        return __('enums.two_factor_policy.'.$this->value);
    }

    public static function for(Tenant $tenant): self
    {
        return self::tryFrom((string) ($tenant->settings['two_factor'] ?? '')) ?? self::Off;
    }

    /** Whether the organization makes this member set up a second factor before working in it. */
    public static function requires(Tenant $tenant, User $user): bool
    {
        return match (self::for($tenant)) {
            self::Off => false,
            self::Staff => $user->permissionKeysIn($tenant)->isNotEmpty(),
            self::All => true,
        };
    }
}
