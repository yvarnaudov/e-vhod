<?php

namespace App\Domain\Debts;

use App\Enums\ChargeStatus;
use App\Models\Charge;
use App\Models\DebtStatement;
use App\Models\Payment;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Issues the document for the presence or absence of debts to the етажна собственост (ЗУЕС чл. 23, ал. 1, т. 12) — a notary asks for it when
 * a unit is sold. It says what is unpaid today, separating what is overdue; the number is sequential per organization and year.
 */
class DebtStatementService
{
    public function issue(Unit $unit, ?string $requestedBy, ?User $by): DebtStatement
    {
        $today = today();
        $open = Charge::where('unit_id', $unit->id)->whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])->orderBy('due_date')->orderBy('period')->get()
            ->filter(fn (Charge $c) => $c->outstandingMinor() > 0);

        $lines = $open->map(fn (Charge $c) => [
            'period' => $c->period, 'description' => $c->description, 'due_date' => $c->due_date->toDateString(),
            'amount_minor' => $c->amount_minor, 'paid_minor' => $c->paid_minor, 'outstanding_minor' => $c->outstandingMinor(),
            'overdue' => $c->due_date->lt($today),
        ])->values()->all();

        $outstanding = array_sum(array_column($lines, 'outstanding_minor'));
        $overdue = array_sum(array_map(fn ($l) => $l['overdue'] ? $l['outstanding_minor'] : 0, $lines));

        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction(function () use ($unit, $requestedBy, $by, $today, $lines, $outstanding, $overdue) {
                    $year = $today->year;
                    // the whole organization's numbers, not only the buildings this person may see
                    $seq = (int) DB::table('debt_statements')->where('tenant_id', $unit->tenant_id)->where('year', $year)->max('seq') + 1;

                    return DebtStatement::create([
                        'unit_id' => $unit->id, 'year' => $year, 'seq' => $seq, 'number' => sprintf('%d-%04d', $year, $seq), 'issued_on' => $today,
                        'requested_by' => filled($requestedBy) ? trim($requestedBy) : null, 'outstanding_minor' => $outstanding, 'overdue_minor' => $overdue,
                        'credit_minor' => (int) Payment::where('unit_id', $unit->id)->whereNull('voided_at')->sum('unallocated_minor'),
                        'has_debts' => $outstanding > 0, 'lines' => $lines, 'issued_by' => $by?->getKey(),
                    ]);
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3) {
                    throw $e; // two statements raced for the same number more than three times
                }
            }
        }
    }
}
