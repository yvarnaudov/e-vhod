<?php

namespace App\Domain\Contracts;

use App\Enums\MembershipStatus;
use App\Models\Contract;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\ContractExpiringNotification;
use App\Support\SafeMail;
use Illuminate\Support\Collection;

/**
 * One reminder per contract and end date, sent the first time the notice window (`renewal_notice_days` before the end)
 * is reached. Extending the contract (a new end date) re-arms it. Goes to everyone who manages suppliers.
 */
class ContractReminders
{
    /** Returns the number of contracts reminded about. */
    public function run(): int
    {
        $contracts = Contract::with('supplier', 'building')
            ->whereNotNull('ends_on')->whereDate('ends_on', '>=', today())
            ->get()
            ->filter(fn (Contract $c) => $c->state() === Contract::EXPIRING && $c->reminded_for?->toDateString() !== $c->ends_on->toDateString());

        if ($contracts->isEmpty()) {
            return 0;
        }

        $recipients = $this->recipients();

        foreach ($contracts as $contract) {
            foreach ($recipients as $user) {
                SafeMail::user($user, new ContractExpiringNotification($contract));
            }

            $contract->update(['reminded_for' => $contract->ends_on]);
        }

        return $contracts->count();
    }

    /** @return Collection<int, User> */
    private function recipients()
    {
        return User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)
            ->whereHas('role.permissions', fn ($q) => $q->where('permission', 'suppliers.manage'))->select('user_id'))->get();
    }
}
