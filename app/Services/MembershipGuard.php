<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Enums\Permission;
use App\Models\TenantMembership;
use Illuminate\Validation\ValidationException;

/** Prevents locking a tenant out of its own administration. */
class MembershipGuard
{
    /** Can $membership lose its admin capability (role change, disable, removal, being limited to some buildings)? */
    public function ensureNotLastManager(TenantMembership $membership): void
    {
        $others = TenantMembership::query()
            ->where('status', MembershipStatus::Active)
            ->whereKeyNot($membership->getKey())
            ->where('restricted', false) // a member limited to some buildings cannot administer the organization
            ->whereHas('role.permissions', fn ($q) => $q->where('permission', Permission::MembersManage->value))
            ->count();

        $isManager = ! $membership->restricted && $membership->role->permissions->contains('permission', Permission::MembersManage->value);

        if ($isManager && $others === 0) {
            throw ValidationException::withMessages(['membership' => __('members.last_manager')]);
        }
    }
}
