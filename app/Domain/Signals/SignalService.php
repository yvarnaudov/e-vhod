<?php

namespace App\Domain\Signals;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Enums\MembershipStatus;
use App\Enums\SignalStatus;
use App\Models\Signal;
use App\Models\SignalComment;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\SignalNotification;
use App\Support\SafeMail;

class SignalService
{
    private function mailAllowed(): bool
    {
        return Entitlements::current()->allows(Entitlement::EMAIL_NOTIFICATIONS);
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, ?User $by): Signal
    {
        $signal = Signal::create($data + ['reported_by_user_id' => $by?->getKey()]);

        if ($signal->assigned_to_user_id) {
            $this->notifyAssignee($signal);
        }

        return $signal;
    }

    /** Status changes stamp (or clear) the resolution time and tell the reporter. */
    public function changeStatus(Signal $signal, SignalStatus $status, ?User $by): void
    {
        if ($signal->status === $status) {
            return;
        }

        $signal->update([
            'status' => $status,
            'resolved_at' => $status->isOpen() ? null : now(),
        ]);

        $signal->loadMissing('building');
        $reporter = $signal->reporter()->first(['email', 'user_id']);
        $account = $reporter?->user_id ? User::find($reporter->user_id) : null;

        if ($account) {
            SafeMail::user($account, new SignalNotification($signal, 'status')); // bell and/or mail, as the account chose
        } elseif ($reporter?->email && $this->mailAllowed()) {
            SafeMail::to($reporter->email, new SignalNotification($signal, 'status'));
        }
    }

    public function assign(Signal $signal, ?string $userId): void
    {
        $changed = $signal->assigned_to_user_id !== $userId;
        $signal->update(['assigned_to_user_id' => $userId]);

        if ($changed && $userId) {
            $this->notifyAssignee($signal);
        }
    }

    public function comment(Signal $signal, string $body, bool $internal, ?User $by): SignalComment
    {
        return $signal->comments()->create(['body' => $body, 'internal' => $internal, 'user_id' => $by?->getKey()]);
    }

    /** A signal filed from the portal: tell everyone who can manage signals (bell and/or mail, as each chose). */
    public function notifyStaffOfNew(Signal $signal): void
    {
        $signal->loadMissing('building');
        $managers = User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)
            ->whereHas('role.permissions', fn ($q) => $q->where('permission', 'signals.manage'))->select('user_id'))
            ->where('id', '!=', $signal->reported_by_user_id)->get();

        foreach ($managers as $manager) {
            SafeMail::user($manager, new SignalNotification($signal, 'new'));
        }
    }

    private function notifyAssignee(Signal $signal): void
    {
        $assignee = User::find($signal->assigned_to_user_id);

        if ($assignee) {
            $signal->loadMissing('building');
            SafeMail::user($assignee, new SignalNotification($signal, 'assigned'));
        }
    }
}
