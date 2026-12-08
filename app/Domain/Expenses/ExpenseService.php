<?php

namespace App\Domain\Expenses;

use App\Domain\Banking\BankService;
use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Models\FundTransfer;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseService
{
    public function __construct(private CurrentTenant $current) {}

    /** Expenses above this amount need approval before they can be paid; null = approval is off. */
    public function approvalThreshold(): ?int
    {
        $value = $this->current->get()->settings['expense_approval_threshold_minor'] ?? null;

        return $value === null || $value === '' ? null : (int) $value;
    }

    public function needsApproval(int $amountMinor): bool
    {
        $threshold = $this->approvalThreshold();

        return $threshold !== null && $amountMinor > $threshold;
    }

    /**
     * @param  array<string, mixed>  $data  validated expense attributes
     * @param  string|null  $paidOn  when given and no approval is needed, the expense is paid right away
     */
    public function create(array $data, ?User $by, ?string $paidOn = null): Expense
    {
        return DB::transaction(function () use ($data, $by, $paidOn) {
            $expense = Expense::create($data + [
                'currency' => $this->current->get()->currency,
                'status' => $this->needsApproval($data['amount_minor']) ? ExpenseStatus::Draft : ExpenseStatus::Approved,
                'created_by' => $by?->getKey(),
            ]);

            if ($expense->status === ExpenseStatus::Approved) {
                $expense->update(['approved_by' => $by?->getKey(), 'approved_at' => now()]);

                if ($paidOn) {
                    $this->pay($expense, CarbonImmutable::parse($paidOn));
                }
            }

            return $expense;
        });
    }

    public function approve(Expense $expense, User $by): void
    {
        $this->assertStatus($expense, [ExpenseStatus::Draft]);

        $expense->update(['status' => ExpenseStatus::Approved, 'approved_by' => $by->getKey(), 'approved_at' => now()]);
    }

    /** Money leaves the fund: one `out` entry in the append-only ledger. */
    public function pay(Expense $expense, CarbonInterface $on): void
    {
        $this->assertStatus($expense, [ExpenseStatus::Approved]);

        DB::transaction(function () use ($expense, $on) {
            $expense->update(['status' => ExpenseStatus::Paid, 'paid_on' => $on]);

            FundTransaction::create([
                'building_id' => $expense->building_id,
                'fund_id' => $expense->fund_id,
                'direction' => 'out',
                'amount_minor' => $expense->amount_minor,
                'occurred_on' => $on,
                'source_type' => 'expense',
                'source_id' => $expense->id,
                'description' => $expense->description ?: $expense->document_number,
            ]);
        });
    }

    /** Cancel an expense. If it was already paid, an opposite entry puts the money back into the fund. */
    public function void(Expense $expense, string $reason): void
    {
        $this->assertStatus($expense, [ExpenseStatus::Draft, ExpenseStatus::Approved, ExpenseStatus::Paid]);

        DB::transaction(function () use ($expense, $reason) {
            if ($expense->status === ExpenseStatus::Paid) {
                FundTransaction::create([
                    'building_id' => $expense->building_id,
                    'fund_id' => $expense->fund_id,
                    'direction' => 'in',
                    'amount_minor' => $expense->amount_minor,
                    'occurred_on' => now(),
                    'source_type' => 'expense_void',
                    'source_id' => $expense->id,
                    'description' => $reason,
                ]);
            }

            $expense->update(['status' => ExpenseStatus::Void, 'void_reason' => $reason]);
            app(BankService::class)->releaseFor(expenseId: $expense->id);
        });
    }

    public function transfer(Fund $from, Fund $to, int $amountMinor, CarbonInterface $on, string $reason, ?User $by): FundTransfer
    {
        if ($from->is($to) || $from->building_id !== $to->building_id) {
            throw ValidationException::withMessages(['to_fund_id' => __('expenses.transfer_same_building')]);
        }
        if ($amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => __('fees.invalid_amount')]);
        }

        return DB::transaction(function () use ($from, $to, $amountMinor, $on, $reason, $by) {
            $transfer = FundTransfer::create([
                'building_id' => $from->building_id, 'from_fund_id' => $from->id, 'to_fund_id' => $to->id,
                'amount_minor' => $amountMinor, 'occurred_on' => $on, 'reason' => $reason, 'created_by' => $by?->getKey(),
            ]);

            foreach ([[$from, 'out'], [$to, 'in']] as [$fund, $direction]) {
                FundTransaction::create([
                    'building_id' => $fund->building_id, 'fund_id' => $fund->id, 'direction' => $direction, 'amount_minor' => $amountMinor,
                    'occurred_on' => $on, 'source_type' => 'transfer', 'source_id' => $transfer->id, 'description' => $reason,
                ]);
            }

            return $transfer;
        });
    }

    /** @param list<ExpenseStatus> $allowed */
    private function assertStatus(Expense $expense, array $allowed): void
    {
        if (! in_array($expense->status, $allowed, true)) {
            throw ValidationException::withMessages(['expense' => __('expenses.invalid_state', ['status' => $expense->status->label()])]);
        }
    }
}
