<?php

namespace App\Domain\Epay;

use App\Domain\Expenses\ExpenseService;
use App\Domain\Payments\PaymentService;
use App\Enums\BankTransactionStatus;
use App\Enums\ExpenseStatus;
use App\Enums\PaymentMethod;
use App\Models\BankTransaction;
use App\Models\Building;
use App\Models\EpayMerchant;
use App\Models\EpayNotification;
use App\Models\EpaySettlement;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Fund;
use App\Models\Payment;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\BuildingAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What people do about ePay money after the protocol has recorded it: say whose an unrecognised payment is, and tie the
 * transfer ePay makes to the bank to the payments it pays out.
 *
 * ePay pays the building in one transfer (weekly, monthly…) minus its fee, so the bank row never matches a unit by itself.
 * The payments are in the books from the day they were made; the transfer only moves them from "in transit" to the bank.
 */
class EpayService
{
    public function __construct(private PaymentService $payments, private ExpenseService $expenses) {}

    /** The building the member works in (ePay is set up per building: each етажна собственост is its own merchant). */
    public function building(): ?Building
    {
        $id = app(BuildingAccess::class)->chosen() ?? Building::orderBy('name')->value('id');

        return $id ? Building::find($id) : null;
    }

    public function merchantOf(Building $building): ?EpayMerchant
    {
        return EpayMerchant::where('building_id', $building->id)->first();
    }

    /** An ePay number nobody owned: the person now says which unit it was for, and it becomes a normal payment. */
    public function assign(EpayNotification $notification, Unit $unit, ?User $by): Payment
    {
        if ($notification->status !== EpayNotification::UNMATCHED) {
            throw ValidationException::withMessages(['notification' => __('epay.errors.notification_open')]);
        }
        if ($unit->building_id !== $notification->building_id) {
            throw ValidationException::withMessages(['unit_id' => __('epay.errors.unit_building')]);
        }

        return DB::transaction(function () use ($notification, $unit, $by) {
            $payment = $this->payments->record(
                $unit, $notification->amount_minor, PaymentMethod::Epay,
                CarbonImmutable::parse($notification->paid_at->setTimezone('Europe/Sofia')->toDateString()), $by,
                ['reference' => __('epay.reference', ['tid' => $notification->tid]), 'note' => EpayProtocol::noteFor($notification->tid)],
            );

            $notification->update(['status' => EpayNotification::APPLIED, 'unit_id' => $unit->id, 'payment_id' => $payment->id]);

            return $payment;
        });
    }

    /** ePay payments the bank has not received yet: counted in the books, not in the bank balance. */
    /**
     * Does a bank row look like ePay's payout? The payer is «Ипей АД» (ePay.bg) or «Изипей АД» (EasyPay) under one of their spellings; banks write
     * it in Cyrillic or Latin, sometimes only in the reason. A hint to put it first, never a decision: any row can still be chosen.
     */
    public static function looksLikePayout(?string $counterparty, ?string $reference): bool
    {
        return (bool) preg_match('/(?<!\pL)e[\s.-]?pay(?!\pL)|easy[\s.-]?pay|(?<!\pL)(изи[\s.-]?)?ипей(?!\pL)|изи[\s.-]?пей/iu', trim(($counterparty ?? '').' '.($reference ?? '')));
    }

    /** The largest fee taken as plausible when the payments for a payout are suggested: ePay's fees are a few per cent at most. */
    public const MAX_SUGGESTED_FEE = 0.05;

    /**
     * Which payments on their way does this payout most likely cover? ePay pays out everything collected up to a day, oldest first,
     * minus its fee: so the oldest payments made by the transfer's day, as few as reach its sum, if what is left over (the fee) is
     * between nothing and five per cent of them. Otherwise nothing is suggested and the person picks by hand.
     *
     * @param  iterable<array{id: string, amount_minor: int, received_on: string}>  $payments
     * @return array{ids: list<string>, fee_minor: int}|null
     */
    public static function suggest(iterable $payments, int $receivedMinor, string $bookedOn): ?array
    {
        $ids = [];
        $gross = 0;

        foreach (collect($payments)->filter(fn ($p) => $p['received_on'] <= $bookedOn)->sortBy('received_on') as $payment) {
            $ids[] = $payment['id'];
            $gross += $payment['amount_minor'];

            if ($gross >= $receivedMinor) {
                $fee = $gross - $receivedMinor;

                return $fee <= $gross * self::MAX_SUGGESTED_FEE ? ['ids' => $ids, 'fee_minor' => $fee] : null;
            }
        }

        return null;
    }

    /**
     * Ties ePay's payout to its payments without anyone, but only when there is no doubt: the row looks like ePay's and the
     * oldest payments on their way add up to exactly what the bank received (no fee in between). Anything else waits on the
     * ePay page with the suggestion ticked, for a person to check against ePay's report.
     */
    public function settleExact(BankTransaction $transaction, ?User $by): ?EpaySettlement
    {
        if (! $transaction->isIncoming() || $transaction->status !== BankTransactionStatus::Unmatched
            || ! self::looksLikePayout($transaction->counterparty_name, $transaction->reference)) {
            return null;
        }

        $payments = $this->unsettled($transaction->account->building_id)->orderBy('received_on')->orderBy('receipt_number')->get(['id', 'amount_minor', 'received_on'])
            ->map(fn (Payment $p) => ['id' => $p->id, 'amount_minor' => $p->amount_minor, 'received_on' => $p->received_on->toDateString()]);
        $suggestion = self::suggest($payments, $transaction->amount_minor, $transaction->booked_on->toDateString());

        if ($suggestion === null || $suggestion['fee_minor'] !== 0) {
            return null;
        }

        try {
            return $this->settle($transaction, $suggestion['ids'], $by);
        } catch (ValidationException) {
            return null;                                          // someone tied it meanwhile: leave it to the page
        }
    }

    public function inTransitMinor(string $buildingId): int
    {
        return (int) $this->unsettled($buildingId)->sum('amount_minor');
    }

    /** @return Builder<Payment> */
    public function unsettled(string $buildingId)
    {
        return Payment::where('building_id', $buildingId)->where('method', PaymentMethod::Epay)->whereNull('voided_at')->whereNull('epay_settlement_id');
    }

    /**
     * The transfer from ePay covers these payments. What the bank received is less than what they add up to by ePay's fee:
     * that difference is booked as a paid expense «Банкови такси», so the funds and the bank agree again.
     *
     * @param  list<string>  $paymentIds
     */
    public function settle(BankTransaction $transaction, array $paymentIds, ?User $by): EpaySettlement
    {
        $paymentIds = array_values(array_unique($paymentIds));

        if ($paymentIds === []) {
            throw ValidationException::withMessages(['payments' => __('epay.errors.no_payments')]);
        }

        return DB::transaction(function () use ($transaction, $paymentIds, $by) {
            $transaction = BankTransaction::with('account')->lockForUpdate()->findOrFail($transaction->id);

            if ($transaction->status !== BankTransactionStatus::Unmatched) {
                throw ValidationException::withMessages(['transaction' => __('epay.errors.not_open')]);
            }
            if (! $transaction->isIncoming()) {
                throw ValidationException::withMessages(['transaction' => __('epay.errors.not_incoming')]);
            }

            $buildingId = $transaction->account->building_id;
            $payments = Payment::whereIn('id', $paymentIds)->lockForUpdate()->get();

            if ($payments->count() !== count($paymentIds) || $payments->contains(fn (Payment $p) => $p->method !== PaymentMethod::Epay
                || $p->isVoid() || $p->epay_settlement_id !== null || $p->building_id !== $buildingId)) {
                throw ValidationException::withMessages(['payments' => __('epay.errors.payments_invalid')]);
            }

            $gross = (int) $payments->sum('amount_minor');
            $fee = $gross - $transaction->amount_minor;

            if ($fee < 0) {
                throw ValidationException::withMessages(['payments' => __('epay.errors.gross_less_than_received')]);
            }

            $expense = $fee > 0 ? $this->feeExpense($buildingId, $fee, $transaction, $by) : null;

            $settlement = EpaySettlement::create([
                'building_id' => $buildingId, 'bank_transaction_id' => $transaction->id, 'gross_minor' => $gross, 'fee_minor' => $fee,
                'expense_id' => $expense?->id, 'settled_by' => $by?->getKey(),
            ]);

            Payment::whereIn('id', $paymentIds)->update(['epay_settlement_id' => $settlement->id]);
            $transaction->update(['status' => BankTransactionStatus::Matched]);

            return $settlement;
        });
    }

    /** Takes the transfer apart again: the fee expense is voided, the payments are "in transit" and the bank row needs review again. */
    public function undo(EpaySettlement $settlement): void
    {
        DB::transaction(function () use ($settlement) {
            $expense = $settlement->expense;

            if ($expense && $expense->status !== ExpenseStatus::Void) {
                $this->expenses->void($expense, __('epay.settlement_undone'));
            }

            Payment::where('epay_settlement_id', $settlement->id)->update(['epay_settlement_id' => null]);
            $settlement->transaction()->update(['status' => BankTransactionStatus::Unmatched]);
            $settlement->delete();
        });
    }

    /** ePay already kept its fee: it is not an expense that waits for the board's approval. */
    private function feeExpense(string $buildingId, int $fee, BankTransaction $transaction, ?User $by): Expense
    {
        $expense = Expense::create([
            'building_id' => $buildingId,
            'fund_id' => Fund::where('building_id', $buildingId)->where('kind', 'maintenance')->firstOrFail()->id,
            'category_id' => ExpenseCategory::firstOrCreate(['name' => __('expense_categories.bank_fees')])->id,
            'amount_minor' => $fee,
            'currency' => $transaction->currency,
            'incurred_on' => $transaction->booked_on,
            'description' => __('epay.settlement_fee', ['date' => $transaction->booked_on->format('d.m.Y')]),
            'status' => ExpenseStatus::Approved,
            'approved_by' => $by?->getKey(),
            'approved_at' => now(),
            'created_by' => $by?->getKey(),
        ]);

        $this->expenses->pay($expense, $transaction->booked_on);

        return $expense->refresh();
    }
}
