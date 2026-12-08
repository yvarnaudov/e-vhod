<?php

namespace App\Services;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Entitlements\PortalSeats;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Support\SafeMail;
use App\Tenancy\CurrentTenant;
use Illuminate\Validation\ValidationException;

/** Invites an e-mail address to the current organization with a role (staff or portal). */
class MemberInviter
{
    public function __construct(private CurrentTenant $current) {}

    /**
     * Returns whether the invitation e-mail could be sent (the invitation exists either way).
     *
     * @param  list<string>|null  $buildingIds  limit the new member to these buildings (null = all)
     *
     * @throws ValidationException when the address is already a member or the plan does not allow the role
     */
    public function invite(string $email, Role $role, User $inviter, string $errorKey = 'role_id', string $emailKey = 'email', ?array $buildingIds = null): bool
    {
        $tenant = $this->current->get();
        $email = mb_strtolower($email);

        $existing = User::where('email', $email)->first();
        if ($existing && $existing->belongsToTenant($tenant)) {
            throw ValidationException::withMessages([$emailKey => __('members.already_member')]);
        }

        if (PortalSeats::isPortal($role)) {
            $entitlements = Entitlements::for($tenant);
            $entitlements->ensureAllows(Entitlement::PORTAL, $errorKey);
            $entitlements->ensureCanAdd(Entitlement::MAX_PORTAL_USERS, PortalSeats::used($email), $errorKey);
        }

        $invitation = Invitation::issue($email, $role, $inviter, $buildingIds);

        return SafeMail::to($email, new InvitationNotification($invitation, $tenant->name, $inviter->name));
    }
}
