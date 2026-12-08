<?php

namespace App\Domain\Reminders;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Enums\ChargeStatus;
use App\Enums\MembershipStatus;
use App\Models\BankAccount;
use App\Models\Charge;
use App\Models\Person;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\ChargeReminderNotification;
use App\Notifications\NotificationPreferences;
use App\Support\Iban;
use App\Support\SafeMail;
use App\Tenancy\CurrentTenant;

/**
 * Overdue-charge reminders by e-mail. Off by default; per organization: send when a charge is `after_days` overdue,
 * and again every `repeat_days` while it stays unpaid. One mail per unit lists everything overdue.
 */
class ReminderService
{
    public const DEFAULTS = ['enabled' => false, 'after_days' => 7, 'repeat_days' => 14];

    public function __construct(private CurrentTenant $current) {}

    /** @return array{enabled: bool, after_days: int, repeat_days: int} */
    public function settings(): array
    {
        $s = ($this->current->get()->settings['reminders'] ?? []) + self::DEFAULTS;

        return ['enabled' => (bool) $s['enabled'], 'after_days' => (int) $s['after_days'], 'repeat_days' => (int) $s['repeat_days']];
    }

    /** Returns the number of reminder mails sent (one per unit and recipient). */
    public function run(): int
    {
        $s = $this->settings();

        if (! $s['enabled'] || ! Entitlements::current()->allows(Entitlement::EMAIL_NOTIFICATIONS)) {
            return 0;
        }

        $overdue = Charge::whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])->whereDate('due_date', '<', today())->get();
        $dueForReminder = fn (Charge $c) => $c->due_date->lte(today()->subDays($s['after_days']))
            && ($c->reminded_at === null || $c->reminded_at->lte(now()->subDays($s['repeat_days'])));

        $sent = 0;

        foreach ($overdue->groupBy('unit_id') as $unitId => $charges) {
            if (! $charges->contains($dueForReminder)) {
                continue;
            }

            $unit = Unit::with(['type:id,name', 'entrance:id,name', 'building:id,name'])->find($unitId);
            $emails = Person::whereNotNull('email')
                ->whereHas('ownerships', fn ($o) => $o->where('unit_id', $unitId)->where(fn ($o) => $o->whereNull('valid_to')->orWhere('valid_to', '>=', today())))
                ->pluck('email')->map(fn ($e) => mb_strtolower($e))->unique();

            $emails = $emails->reject(fn ($e) => NotificationPreferences::mailOptedOut($e, 'charges'))->values();
            $accounts = $this->ownerAccounts($unitId);

            if ($emails->isEmpty() && $accounts->isEmpty()) {
                continue; // nobody to write to; try again next time
            }

            $account = BankAccount::where('building_id', $unit->building_id)->orderByDesc('is_default')->first();
            $notification = new ChargeReminderNotification(
                $unit->building->name, $unit->label(),
                $charges->sortBy('due_date')->map(fn (Charge $c) => ['description' => $c->description, 'due' => $c->due_date->format('d.m.Y'), 'amount' => $c->outstandingMinor()])->values()->all(),
                $charges->first()->currency,
                $account ? ['bank' => $account->bank_name, 'iban' => Iban::format($account->iban), 'holder' => $account->account_holder] : null,
                $unitId,
            );

            foreach ($emails as $email) {
                $sent += SafeMail::to($email, $notification) ? 1 : 0;
            }
            foreach ($accounts as $user) {
                SafeMail::user($user, $notification);   // the bell (their e-mail went out by address above)
            }

            Charge::whereIn('id', $charges->pluck('id'))->update(['reminded_at' => now()]);
        }

        return $sent;
    }

    /** Accounts of the unit's current owners. @return \Illuminate\Support\Collection<int, User> */
    private function ownerAccounts(string $unitId)
    {
        $userIds = Person::whereNotNull('user_id')
            ->whereHas('ownerships', fn ($o) => $o->where('unit_id', $unitId)->where(fn ($o) => $o->whereNull('valid_to')->orWhere('valid_to', '>=', today())))
            ->pluck('user_id')->unique();

        return User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)->whereIn('user_id', $userIds)->select('user_id'))->get();
    }
}
