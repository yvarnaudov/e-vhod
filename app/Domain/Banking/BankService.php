<?php

namespace App\Domain\Banking;

use App\Domain\Expenses\ExpenseService;
use App\Domain\Payments\PaymentService;
use App\Enums\BankTransactionStatus;
use App\Enums\ExpenseStatus;
use App\Enums\PaymentMethod;
use App\Models\BankTransaction;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Turns reviewed bank transactions into payments / expenses, and undoes that link when they are voided. */
class BankService
{
    public function __construct(private PaymentService $payments, private ExpenseService $expenses) {}

    /** An incoming transfer becomes a payment (allocated to the unit's oldest charges, remainder is an advance). */
    public function confirmIncoming(BankTransaction $tx, Unit $unit, ?User $by): Payment
    {
        $this->assertOpen($tx);

        if (! $tx->isIncoming()) {
            throw ValidationException::withMessages(['transaction' => __('bank.errors.not_incoming')]);
        }
        if ($unit->building_id !== $tx->account->building_id) {
            throw ValidationException::withMessages(['unit_id' => __('bank.errors.unit_building')]);
        }

        return DB::transaction(function () use ($tx, $unit, $by) {
            $payment = $this->payments->record(
                $unit, $tx->amount_minor, PaymentMethod::BankTransfer, $tx->booked_on, $by,
                ['reference' => $tx->reference, 'note' => $tx->counterparty_name ? __('bank.paid_by', ['name' => $tx->counterparty_name]) : null],
            );

            $payment->update(['bank_account_id' => $tx->bank_account_id, 'bank_transaction_id' => $tx->id]);
            $tx->update(['status' => BankTransactionStatus::Matched, 'matched_payment_id' => $payment->id]);

            return $payment;
        });
    }

    /** An outgoing transfer settles an existing expense of the same amount. */
    public function linkExpense(BankTransaction $tx, Expense $expense): void
    {
        $this->assertOpen($tx);

        if ($tx->isIncoming() || -$tx->amount_minor !== $expense->amount_minor) {
            throw ValidationException::withMessages(['expense_id' => __('bank.errors.expense_amount')]);
        }
        if ($expense->building_id !== $tx->account->building_id) {
            throw ValidationException::withMessages(['expense_id' => __('bank.errors.unit_building')]);
        }
        if (BankTransaction::where('matched_expense_id', $expense->id)->exists()) {
            throw ValidationException::withMessages(['expense_id' => __('bank.errors.expense_linked')]);
        }

        DB::transaction(function () use ($tx, $expense) {
            if ($expense->status === ExpenseStatus::Approved) {
                $this->expenses->pay($expense, $tx->booked_on);
            } elseif ($expense->status !== ExpenseStatus::Paid) {
                throw ValidationException::withMessages(['expense_id' => __('bank.errors.expense_state')]);
            }

            $tx->update(['status' => BankTransactionStatus::Matched, 'matched_expense_id' => $expense->id]);
        });
    }

    /** Creates a paid expense straight from an outgoing transfer. Large amounts must go through approval first. */
    public function createExpense(BankTransaction $tx, array $data, ?User $by): Expense
    {
        $this->assertOpen($tx);

        if ($tx->isIncoming()) {
            throw ValidationException::withMessages(['transaction' => __('bank.errors.not_outgoing')]);
        }
        if ($this->expenses->needsApproval(-$tx->amount_minor)) {
            throw ValidationException::withMessages(['transaction' => __('bank.errors.needs_approval')]);
        }

        return DB::transaction(function () use ($tx, $data, $by) {
            $expense = $this->expenses->create([
                'building_id' => $tx->account->building_id,
                'fund_id' => $data['fund_id'],
                'category_id' => $data['category_id'],
                'supplier_id' => $data['supplier_id'] ?? null,
                'amount_minor' => -$tx->amount_minor,
                'incurred_on' => $tx->booked_on,
                'description' => $data['description'] ?? $tx->reference,
                'document_number' => $data['document_number'] ?? null,
            ], $by, $tx->booked_on->toDateString());

            $tx->update(['status' => BankTransactionStatus::Matched, 'matched_expense_id' => $expense->id]);

            return $expense;
        });
    }

    public function ignore(BankTransaction $tx): void
    {
        $this->assertOpen($tx);
        $tx->update(['status' => BankTransactionStatus::Ignored]);
    }

    public function restore(BankTransaction $tx): void
    {
        if ($tx->status === BankTransactionStatus::Ignored) {
            $tx->update(['status' => BankTransactionStatus::Unmatched]);
        }
    }

    /** When a payment or expense that was created from a bank transaction is voided, the transaction needs review again. */
    public function releaseFor(?string $paymentId = null, ?string $expenseId = null): void
    {
        BankTransaction::query()
            ->when($paymentId, fn ($q) => $q->where('matched_payment_id', $paymentId))
            ->when($expenseId, fn ($q) => $q->where('matched_expense_id', $expenseId))
            ->where('status', BankTransactionStatus::Matched)
            ->update(['status' => BankTransactionStatus::Unmatched, 'matched_payment_id' => null, 'matched_expense_id' => null]);
    }

    private function assertOpen(BankTransaction $tx): void
    {
        if ($tx->status !== BankTransactionStatus::Unmatched) {
            throw ValidationException::withMessages(['transaction' => __('bank.errors.not_open')]);
        }
    }
}
