<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SignInSecurityNotification;
use App\Support\SafeMail;
use Carbon\CarbonImmutable;

/**
 * Changes to how a user signs in (two-factor, recovery codes, passkeys) are user-level: they are journalled in every organization
 * the user works in, so each admin sees their members' sign-in security, and the user gets an e-mail, so a change they did not make
 * does not go unnoticed (a mail failure never stops the action). Written for the user themself, who is not signed in yet when a
 * recovery code lets them in.
 */
class SignInJournal
{
    /** @param  array<string, string|int>  $details  shown in the mail (count, name) and kept with the entry */
    public function record(User $user, string $event, array $details = []): void
    {
        $ip = app()->runningInConsole() ? null : request()->ip();

        $user->memberships()->where('status', MembershipStatus::Active)->pluck('tenant_id')
            ->each(fn ($tenantId) => (new AuditLog)->forceFill([
                'tenant_id' => $tenantId,
                'user_id' => $user->getKey(),
                'user_name' => $user->name,
                'action' => $event,
                'auditable_type' => 'user',
                'auditable_id' => $user->getKey(),
                'label' => mb_substr($user->name, 0, 255),
                'new_values' => $details ?: null,
                'ip' => $ip,
            ])->save());

        SafeMail::user($user, new SignInSecurityNotification($event, $ip, CarbonImmutable::now(), $details));
    }
}
