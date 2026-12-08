<?php

namespace App\Entitlements;

use App\Enums\MembershipStatus;
use App\Enums\SystemRole;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\TenantMembership;

/**
 * Portal users = active members holding a portal role (owner / resident) plus pending invitations to one.
 * Staff memberships never count against max_portal_users.
 */
class PortalSeats
{
    /** @return list<string> */
    private static function portalKeys(): array
    {
        return array_map(fn (SystemRole $r) => $r->value, array_filter(SystemRole::cases(), fn (SystemRole $r) => $r->isPortal()));
    }

    public static function isPortal(Role $role): bool
    {
        return in_array($role->key, self::portalKeys(), true);
    }

    /** Must run in a tenant context. $exceptEmail: an invitation being re-issued must not count twice. */
    public static function used(?string $exceptEmail = null): int
    {
        $members = TenantMembership::where('status', MembershipStatus::Active)
            ->whereHas('role', fn ($q) => $q->whereIn('key', self::portalKeys()))
            ->count();

        $pending = Invitation::whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->when($exceptEmail, fn ($q) => $q->where('email', '!=', $exceptEmail))
            ->whereHas('role', fn ($q) => $q->whereIn('key', self::portalKeys()))
            ->count();

        return $members + $pending;
    }
}
