<?php

namespace App\Domain\Fees;

use App\Enums\MembershipStatus;
use App\Models\Charge;
use App\Models\Ownership;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\NewChargesNotification;
use App\Support\SafeMail;
use App\Tenancy\CurrentTenant;

/**
 * Tells the owners that have an account about charges created since the last time: ONE notification per owner listing
 * their units, however many fee schedules produced charges. Called after every generation (the daily command, the
 * "generate" buttons, a launched campaign); anything missed is picked up by the next call, because a charge is only
 * ever announced once (`notified_at`). Charges of units without an owner account are simply marked.
 */
class ChargeDigest
{
    public function __construct(private CurrentTenant $current) {}

    /** Returns the number of accounts notified. */
    public function send(): int
    {
        $charges = Charge::whereNull('notified_at')->whereNotNull('generated_at')->where('status', '!=', 'void')
            ->with(['unit.type:id,name', 'unit.entrance:id,name', 'unit.building:id,name'])->get();

        if ($charges->isEmpty()) {
            return 0;
        }

        Charge::whereIn('id', $charges->pluck('id'))->update(['notified_at' => now()]);   // first: a failing mail must not make it announce twice

        $byUnit = $charges->groupBy('unit_id');
        $owners = Ownership::whereIn('unit_id', $byUnit->keys())
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today()))
            ->with('person:id,user_id')->get()
            ->filter(fn (Ownership $o) => $o->person?->user_id !== null)
            ->groupBy(fn (Ownership $o) => $o->person->user_id);

        $active = TenantMembership::where('status', MembershipStatus::Active)->whereIn('user_id', $owners->keys())->pluck('user_id')->flip();
        $currency = $this->current->get()->currency;
        $sent = 0;

        foreach (User::whereIn('id', $owners->keys())->get() as $user) {
            if (! isset($active[$user->id])) {
                continue;
            }

            $lines = $owners[$user->id]->pluck('unit_id')->unique()->map(function (string $unitId) use ($byUnit) {
                $rows = $byUnit[$unitId];

                return ['unit_id' => $unitId, 'unit' => $rows->first()->unit->building->name.' · '.$rows->first()->unit->label(), 'count' => $rows->count(), 'amount' => (int) $rows->sum('amount_minor')];
            })->values()->all();

            SafeMail::user($user, new NewChargesNotification($lines, $currency));
            $sent++;
        }

        return $sent;
    }
}
