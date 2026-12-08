<?php

namespace App\Jobs;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MemberInviter;
use App\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Validation\ValidationException;

/**
 * Sends the portal invitations of a bulk invite one by one, off the request (mail servers are slow).
 * Never retried: a retry would mail the people who were already invited a second time.
 */
class InvitePortalMembers implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** @param  list<array{email: string, role: string}>  $invites */
    public function __construct(public string $tenantId, public string $inviterId, public array $invites) {}

    public function handle(CurrentTenant $current, MemberInviter $inviter): void
    {
        $tenant = Tenant::find($this->tenantId);
        $by = User::find($this->inviterId);

        if (! $tenant || ! $by) {
            return;
        }

        $current->run($tenant, function () use ($inviter, $by) {
            $roles = Role::whereIn('key', array_unique(array_column($this->invites, 'role')))->get()->keyBy('key');

            foreach ($this->invites as $invite) {
                try {
                    $inviter->invite($invite['email'], $roles->get($invite['role']), $by);
                } catch (ValidationException) {
                    // Became a member or ran out of seats since the request: the rest still go out.
                }
            }
        });
    }
}
