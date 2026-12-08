<?php

namespace App\Domain\Payments;

use App\Domain\Banking\BankService;
use App\Enums\ChargeStatus;
use App\Enums\MembershipStatus;
use App\Enums\PaymentMethod;
use App\Models\Charge;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentSequence;
use App\Models\Person;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\PaymentReceivedNotification;
use App\Support\SafeMail;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(private PaymentAllocator $allocator, private CurrentTenant $current) {}

    /** Open/partial charges of a unit, oldest due date first. @return Collection<int, Charge> */
    public function outstandingCharges(Unit $unit, bool $lock = false): Collection
    {
        return Charge::query()
            ->with('schedule:id,fund_id')
            ->where('unit_id', $unit->id)
            ->whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])
            ->orderBy('due_date')->orderBy('period')->orderBy('created_at')->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();
    }

    /** What would happen to this amount if allocated automatically. @return array{allocations: array<string,int>, remainder: int} */
    public function suggest(Unit $unit, int $amountMinor): array
    {
        return $this->allocator->allocate($amountMinor, $this->outstandingCharges($unit)->map(fn (Charge $c) => [
            'id' => $c->id, 'outstanding' => $c->outstandingMinor(),
        ])->all());
    }

    /**
     * Record a payment. $allocations (charge id => minor) overrides the automatic oldest-first allocation.
     *
     * @param  array<string, int>|null  $allocations
     * @param  array{reference?: ?string, note?: ?string, payer_person_id?: ?string}  $meta
     */
    public function record(Unit $unit, int $amountMinor, PaymentMethod $method, CarbonInterface $receivedOn, ?User $by = null, array $meta = [], ?array $allocations = null): Payment
    {
        if ($amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => __('payments.amount_positive')]);
        }

        $payment = DB::transaction(function () use ($unit, $amountMinor, $method, $receivedOn, $by, $meta, $allocations) {
            $charges = $this->outstandingCharges($unit, lock: true)->keyBy('id');

            if ($allocations === null) {
                $allocations = $this->allocator->allocate($amountMinor, $charges->map(fn (Charge $c) => [
                    'id' => $c->id, 'outstanding' => $c->outstandingMinor(),
                ])->values()->all())['allocations'];
            } else {
                $this->assertValidManualAllocations($allocations, $amountMinor, $charges);
            }

            $payment = Payment::create([
                'building_id' => $unit->building_id,
                'unit_id' => $unit->id,
                'payer_person_id' => $meta['payer_person_id'] ?? null,
                'amount_minor' => $amountMinor,
                'unallocated_minor' => $amountMinor - array_sum($allocations),
                'currency' => $this->current->get()->currency,
                'method' => $method,
                'received_on' => $receivedOn,
                'receipt_number' => $this->nextReceiptNumber($receivedOn->year),
                'reference' => $meta['reference'] ?? null,
                'note' => $meta['note'] ?? null,
                'recorded_by' => $by?->getKey(),
            ]);

            foreach ($allocations as $chargeId => $minor) {
                $this->allocate($payment, $charges[$chargeId], $minor);
            }

            return $payment->refresh();
        });

        $this->notifyOwners($unit, $payment);

        return $payment;
    }

    /** Owners with an account get the receipt in the bell (and by mail if they want it). */
    private function notifyOwners(Unit $unit, Payment $payment): void
    {
        $userIds = Person::whereHas('ownerships', fn ($q) => $q->where('unit_id', $unit->id)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today())))
            ->whereNotNull('user_id')->pluck('user_id')->unique();

        if ($userIds->isEmpty()) {
            return;
        }

        $unit->loadMissing('type:id,name', 'entrance:id,name');
        $users = User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)->whereIn('user_id', $userIds)->select('user_id'))->get();

        foreach ($users as $user) {
            SafeMail::user($user, new PaymentReceivedNotification($payment, $unit->label()));
        }
    }

    /** Put as much of the unit's advance payments as possible onto its outstanding charges. Returns the minor units applied. */
    public function applyCredit(Unit $unit): int
    {
        return DB::transaction(function () use ($unit) {
            $payments = Payment::where('unit_id', $unit->id)->whereNull('voided_at')->where('unallocated_minor', '>', 0)
                ->orderBy('received_on')->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();

            if ($payments->isEmpty()) {
                return 0;
            }

            $charges = $this->outstandingCharges($unit, lock: true)->keyBy('id');
            $applied = 0;

            foreach ($payments as $payment) {
                $result = $this->allocator->allocate($payment->unallocated_minor, $charges->map(fn (Charge $c) => [
                    'id' => $c->id, 'outstanding' => $c->outstandingMinor(),
                ])->values()->all());

                foreach ($result['allocations'] as $chargeId => $minor) {
                    $this->allocate($payment, $charges[$chargeId], $minor);
                    $applied += $minor;
                }
                $payment->update(['unallocated_minor' => $result['remainder']]);
            }

            return $applied;
        });
    }

    /** Cancel a payment: allocations are reversed (ledger gets opposite entries), charges re-open. Nothing is deleted. */
    public function void(Payment $payment, string $reason, ?User $by = null): void
    {
        if ($payment->isVoid()) {
            return;
        }

        // Money ePay has already paid out to the bank is tied to that transfer: take the transfer apart first.
        if ($payment->epay_settlement_id !== null) {
            throw ValidationException::withMessages(['payment' => __('epay.errors.settled')]);
        }

        DB::transaction(function () use ($payment, $reason, $by) {
            $payment->load('allocations.charge.schedule');

            foreach ($payment->allocations as $allocation) {
                $this->ledger($allocation->charge, $allocation->amount_minor, 'out', 'payment_allocation_void', $allocation->id, $payment->receipt_number);
            }

            app(BankService::class)->releaseFor(paymentId: $payment->id);

            $payment->update([
                'voided_at' => now(), 'void_reason' => $reason, 'voided_by' => $by?->getKey(), 'unallocated_minor' => 0,
            ]);

            foreach ($payment->allocations->pluck('charge')->unique('id') as $charge) {
                $this->refreshCharge($charge);
            }
        });
    }

    private function allocate(Payment $payment, Charge $charge, int $minor): void
    {
        $allocation = PaymentAllocation::create(['payment_id' => $payment->id, 'charge_id' => $charge->id, 'amount_minor' => $minor]);
        $charge->paid_minor += $minor;
        $this->refreshCharge($charge, recompute: false);

        $this->ledger($charge, $minor, 'in', 'payment_allocation', $allocation->id, $payment->receipt_number, $payment->received_on);
    }

    /** Recompute paid amount and status of a charge from its non-void allocations. */
    private function refreshCharge(Charge $charge, bool $recompute = true): void
    {
        if ($recompute) {
            $charge->paid_minor = (int) PaymentAllocation::where('charge_id', $charge->id)
                ->whereHas('payment', fn ($q) => $q->whereNull('voided_at'))->sum('amount_minor');
        }

        if ($charge->status !== ChargeStatus::Void) {
            $charge->status = match (true) {
                $charge->paid_minor >= $charge->amount_minor => ChargeStatus::Paid,
                $charge->paid_minor > 0 => ChargeStatus::Partial,
                default => ChargeStatus::Open,
            };
        }

        $charge->save();
    }

    /** The money lands in the fund of the charge's fee schedule (a campaign's own fund, or the building's current fund for manual charges). */
    private function ledger(Charge $charge, int $minor, string $direction, string $sourceType, string $sourceId, ?string $description, ?CarbonInterface $on = null): void
    {
        $fundId = $charge->schedule?->fund_id
            ?? ($charge->campaign_id ? $charge->loadMissing('campaign:id,fund_id')->campaign?->fund_id : null)
            ?? Fund::where('building_id', $charge->building_id)->where('kind', 'maintenance')->value('id');

        FundTransaction::create([
            'building_id' => $charge->building_id,
            'fund_id' => $fundId,
            'direction' => $direction,
            'amount_minor' => $minor,
            'occurred_on' => $on ?? now(),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'description' => $description,
        ]);
    }

    /** @param array<string, int> $allocations */
    private function assertValidManualAllocations(array $allocations, int $amountMinor, Collection $charges): void
    {
        if (array_sum($allocations) > $amountMinor) {
            throw ValidationException::withMessages(['allocations' => __('payments.allocation_exceeds')]);
        }

        foreach ($allocations as $chargeId => $minor) {
            if (! $charges->has($chargeId) || $minor <= 0 || $minor > $charges[$chargeId]->outstandingMinor()) {
                throw ValidationException::withMessages(['allocations' => __('payments.allocation_invalid')]);
            }
        }
    }

    /** Sequential per tenant and year: 2026-000001. */
    private function nextReceiptNumber(int $year): string
    {
        PaymentSequence::firstOrCreate(['year' => $year], ['last' => 0]);
        $sequence = PaymentSequence::where('year', $year)->lockForUpdate()->firstOrFail();
        $sequence->increment('last');

        return sprintf('%d-%06d', $year, $sequence->last);
    }
}
