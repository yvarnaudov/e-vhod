<?php

namespace App\Domain\Reports;

use App\Enums\AnimalSpecies;
use App\Enums\ChargeStatus;
use App\Enums\OccupancyKind;
use App\Models\Animal;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Charge;
use App\Models\Expense;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Models\Occupancy;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Unit;
use App\Support\Period;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Builds the reports from the append-only fund ledger and the charges, so every figure traces back to money that moved. */
class ReportService
{
    private const SIGN = "case when direction = 'in' then amount_minor else -amount_minor end";

    public function __construct(private CurrentTenant $current) {}

    private function currency(): string
    {
        return $this->current->get()->currency;
    }

    /** Net movement of a fund's ledger strictly before a date. */
    private function netBefore(Fund $fund, CarbonImmutable $date): int
    {
        return (int) FundTransaction::where('fund_id', $fund->id)->whereDate('occurred_on', '<', $date)->selectRaw('coalesce(sum('.self::SIGN.'), 0) as b')->value('b');
    }

    // ---- касова книга ---------------------------------------------------------------------------------------

    public function cashBook(Building $building, ?Fund $only, CarbonImmutable $from, CarbonImmutable $to): Report
    {
        $report = new Report(__('reports.cash_book.title'), [$building->name, __('reports.period', ['from' => $from->format('d.m.Y'), 'to' => $to->format('d.m.Y')])], $this->currency());

        $funds = $only ? collect([$only]) : Fund::where('building_id', $building->id)->orderBy('kind')->get();

        foreach ($funds as $fund) {
            $balance = $fund->opening_balance_minor + $this->netBefore($fund, $from);
            $rows = [['date' => $from->toDateString(), 'type' => '', 'description' => __('reports.opening_balance'), 'in' => null, 'out' => null, 'balance' => $balance]];
            $in = $out = 0;

            $entries = FundTransaction::where('fund_id', $fund->id)->whereDate('occurred_on', '>=', $from)->whereDate('occurred_on', '<=', $to)
                ->orderBy('occurred_on')->orderBy('created_at')->orderBy('id')->get();

            foreach ($entries as $e) {
                $balance += $e->direction === 'in' ? $e->amount_minor : -$e->amount_minor;
                $in += $e->direction === 'in' ? $e->amount_minor : 0;
                $out += $e->direction === 'out' ? $e->amount_minor : 0;
                $rows[] = [
                    'date' => $e->occurred_on->toDateString(), 'type' => __('ledger.types.'.$e->source_type), 'description' => $e->description,
                    'in' => $e->direction === 'in' ? $e->amount_minor : null, 'out' => $e->direction === 'out' ? $e->amount_minor : null, 'balance' => $balance,
                ];
            }

            $report->section($fund->name, [
                ['date', __('reports.col.date'), 'date'], ['type', __('reports.col.type')], ['description', __('reports.col.description')],
                ['in', __('reports.col.in'), 'money'], ['out', __('reports.col.out'), 'money'], ['balance', __('reports.col.balance'), 'money'],
            ], $rows, ['description' => __('reports.closing_balance'), 'in' => $in, 'out' => $out, 'balance' => $balance]);
        }

        return $report;
    }

    // ---- приходи и разходи ----------------------------------------------------------------------------------

    /** @return array{income: array<string, int>, expenses: array<string, int>} labels => net minor units */
    private function incomeAndExpenses(Building $building, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $entries = FundTransaction::whereIn('fund_id', Fund::where('building_id', $building->id)->pluck('id'))
            ->whereDate('occurred_on', '>=', $from)->whereDate('occurred_on', '<=', $to)
            ->whereIn('source_type', ['payment_allocation', 'payment_allocation_void', 'expense', 'expense_void'])->get(['source_type', 'source_id', 'direction', 'amount_minor']);

        $kindOfAllocation = PaymentAllocation::with('charge.schedule:id,kind')->whereIn('id', $entries->whereIn('source_type', ['payment_allocation', 'payment_allocation_void'])->pluck('source_id'))->get()
            ->mapWithKeys(fn (PaymentAllocation $a) => [$a->id => $a->charge->schedule?->kind?->label() ?? __('reports.income_other')]);
        $categoryOfExpense = Expense::with('category:id,name')->whereIn('id', $entries->whereIn('source_type', ['expense', 'expense_void'])->pluck('source_id'))->get()
            ->mapWithKeys(fn (Expense $e) => [$e->id => $e->category->name]);

        $income = $expenses = [];
        foreach ($entries as $e) {
            $signed = $e->direction === 'in' ? $e->amount_minor : -$e->amount_minor;

            if (str_starts_with($e->source_type, 'payment')) {
                $label = $kindOfAllocation[$e->source_id] ?? __('reports.income_other');
                $income[$label] = ($income[$label] ?? 0) + $signed;
            } else {
                $label = $categoryOfExpense[$e->source_id] ?? __('reports.expense_other');
                $expenses[$label] = ($expenses[$label] ?? 0) - $signed;
            }
        }

        // Items that net out to nothing (e.g. a voided expense) are noise on a report.
        $income = array_filter($income, fn ($v) => $v !== 0);
        $expenses = array_filter($expenses, fn ($v) => $v !== 0);

        arsort($income);
        arsort($expenses);

        return compact('income', 'expenses');
    }

    public function incomeExpense(Building $building, CarbonImmutable $from, CarbonImmutable $to): Report
    {
        $report = new Report(__('reports.income_expense.title'), [$building->name, __('reports.period', ['from' => $from->format('d.m.Y'), 'to' => $to->format('d.m.Y')])], $this->currency());
        ['income' => $income, 'expenses' => $expenses] = $this->incomeAndExpenses($building, $from, $to);

        $report->section(__('reports.income'), [['name', __('reports.col.item')], ['amount', __('reports.col.amount'), 'money']],
            collect($income)->map(fn ($v, $k) => ['name' => $k, 'amount' => $v])->values()->all(), ['name' => __('reports.total'), 'amount' => array_sum($income)]);
        $report->section(__('reports.expenses'), [['name', __('reports.col.item')], ['amount', __('reports.col.amount'), 'money']],
            collect($expenses)->map(fn ($v, $k) => ['name' => $k, 'amount' => $v])->values()->all(), ['name' => __('reports.total'), 'amount' => array_sum($expenses)]);
        $report->section(__('reports.result'), [['name', ''], ['amount', __('reports.col.amount'), 'money']],
            [['name' => __('reports.surplus'), 'amount' => array_sum($income) - array_sum($expenses)]]);

        return $report;
    }

    // ---- длъжници -------------------------------------------------------------------------------------------

    private const BUCKETS = ['not_due', 'd1_30', 'd31_60', 'd61_90', 'd90'];

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>} */
    private function debtorRows(?Building $building, CarbonImmutable $asOf, int $minOverdue = 0): array
    {
        // Charges of periods that had started by the date, minus what had been paid by then (so a past date is reproducible).
        $charges = Charge::query()
            ->where('status', '!=', ChargeStatus::Void)->where('period', '<=', $asOf->format('Y-m'))
            ->when($building, fn ($q) => $q->where('building_id', $building->id))
            ->with(['building:id,name', 'unit.type:id,name', 'unit.entrance:id,name', 'unit.ownerships.person:id,name,phone'])
            ->get();

        $paidByThen = PaymentAllocation::whereIn('charge_id', $charges->pluck('id'))
            ->whereHas('payment', fn ($q) => $q->whereDate('received_on', '<=', $asOf)
                ->where(fn ($q) => $q->whereNull('voided_at')->orWhere('voided_at', '>', $asOf->endOfDay())))
            ->selectRaw('charge_id, sum(amount_minor) as s')->groupBy('charge_id')->pluck('s', 'charge_id');
        $outstanding = fn (Charge $c) => max(0, $c->amount_minor - (int) ($paidByThen[$c->id] ?? 0));

        $credits = Payment::whereNull('voided_at')->where('unallocated_minor', '>', 0)->whereIn('unit_id', $charges->pluck('unit_id')->unique())
            ->selectRaw('unit_id, sum(unallocated_minor) as c')->groupBy('unit_id')->pluck('c', 'unit_id');

        $rows = [];
        foreach ($charges->groupBy('unit_id') as $unitId => $unitCharges) {
            $unit = $unitCharges->first()->unit;
            $buckets = array_fill_keys(self::BUCKETS, 0);

            foreach ($unitCharges as $c) {
                $late = (int) $c->due_date->startOfDay()->diffInDays($asOf->startOfDay(), false);
                $bucket = match (true) {
                    $late <= 0 => 'not_due', $late <= 30 => 'd1_30', $late <= 60 => 'd31_60', $late <= 90 => 'd61_90', default => 'd90',
                };
                $buckets[$bucket] += $outstanding($c);
            }

            $overdue = $buckets['d1_30'] + $buckets['d31_60'] + $buckets['d61_90'] + $buckets['d90'];
            if ($overdue <= 0 || $overdue < $minOverdue) {
                continue;
            }

            $owners = $unit->ownerships;
            $rows[] = [
                'building' => $unitCharges->first()->building->name,
                'unit' => $unit->label(),
                'owner' => $owners->map(fn ($o) => $o->person->name)->implode(', '),
                'phone' => $owners->pluck('person.phone')->filter()->first(),
                ...$buckets,
                'overdue' => $overdue,
                'credit' => (int) ($credits[$unitId] ?? 0),
            ];
        }

        usort($rows, fn ($a, $b) => $b['overdue'] <=> $a['overdue']);

        $totals = ['unit' => __('reports.total')] + collect([...self::BUCKETS, 'overdue', 'credit'])->mapWithKeys(fn ($k) => [$k => array_sum(array_column($rows, $k))])->all();

        return compact('rows', 'totals');
    }

    public function debtors(?Building $building, CarbonImmutable $asOf, int $minOverdue = 0): Report
    {
        $report = new Report(__('reports.debtors.title'), [$building?->name ?? __('reports.all_buildings'), __('reports.as_of', ['date' => $asOf->format('d.m.Y')])], $this->currency(), landscape: true);
        ['rows' => $rows, 'totals' => $totals] = $this->debtorRows($building, $asOf, $minOverdue);

        return $report->section(__('reports.debtors.title'), $this->debtorColumns(), $rows, $totals);
    }

    /** @return list<array{0: string, 1: string, 2?: string}> */
    private function debtorColumns(): array
    {
        return [
            ['building', __('reports.col.building')], ['unit', __('reports.col.unit')], ['owner', __('reports.col.owner')], ['phone', __('reports.col.phone')],
            ['not_due', __('reports.col.not_due'), 'money'], ['d1_30', '1–30 '.__('reports.col.days'), 'money'], ['d31_60', '31–60', 'money'],
            ['d61_90', '61–90', 'money'], ['d90', '90+', 'money'], ['overdue', __('reports.col.overdue'), 'money'], ['credit', __('reports.col.credit'), 'money'],
        ];
    }

    // ---- събираемост ----------------------------------------------------------------------------------------

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>} */
    private function collectionRows(?Building $building, int $year): array
    {
        $byPeriod = Charge::query()
            ->where('status', '!=', ChargeStatus::Void)->where('period', 'like', $year.'-%')
            ->when($building, fn ($q) => $q->where('building_id', $building->id))
            ->selectRaw('period, sum(amount_minor) as charged, sum(paid_minor) as paid')->groupBy('period')->orderBy('period')->get();

        $rows = $byPeriod->map(fn ($r) => [
            'period' => Period::label($r->period), 'charged' => (int) $r->charged, 'paid' => (int) $r->paid, 'outstanding' => (int) ($r->charged - $r->paid),
            'rate' => $r->charged > 0 ? $r->paid / $r->charged * 100 : null,
        ])->all();

        $charged = array_sum(array_column($rows, 'charged'));
        $paid = array_sum(array_column($rows, 'paid'));

        return ['rows' => $rows, 'totals' => ['period' => __('reports.total'), 'charged' => $charged, 'paid' => $paid, 'outstanding' => $charged - $paid, 'rate' => $charged > 0 ? $paid / $charged * 100 : null]];
    }

    public function collection(?Building $building, int $year): Report
    {
        $report = new Report(__('reports.collection.title'), [$building?->name ?? __('reports.all_buildings'), (string) $year], $this->currency());
        ['rows' => $rows, 'totals' => $totals] = $this->collectionRows($building, $year);

        return $report->section(__('reports.collection.title'), $this->collectionColumns(), $rows, $totals);
    }

    /** @return list<array{0: string, 1: string, 2?: string}> */
    private function collectionColumns(): array
    {
        return [['period', __('reports.col.period')], ['charged', __('reports.col.charged'), 'money'], ['paid', __('reports.col.paid'), 'money'], ['outstanding', __('reports.col.outstanding'), 'money'], ['rate', __('reports.col.rate'), 'percent']];
    }

    /** The funds of a building over a period: opening, payments in, expenses, transfers/corrections, closing. */
    private function fundSection(Report $report, Building $building, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $rows = [];
        foreach (Fund::where('building_id', $building->id)->orderBy('kind')->get() as $fund) {
            $opening = $fund->opening_balance_minor + $this->netBefore($fund, $from);
            $net = fn (array $types) => (int) FundTransaction::where('fund_id', $fund->id)->whereDate('occurred_on', '>=', $from)->whereDate('occurred_on', '<=', $to)
                ->whereIn('source_type', $types)->selectRaw('coalesce(sum('.self::SIGN.'), 0) as b')->value('b');

            $payments = $net(['payment_allocation', 'payment_allocation_void']);
            $expenses = $net(['expense', 'expense_void']);
            $transfers = $net(['transfer']);
            $other = $net(['opening', 'adjustment']);

            $rows[] = ['fund' => $fund->name, 'opening' => $opening, 'payments' => $payments, 'expenses' => $expenses, 'transfers' => $transfers + $other, 'closing' => $opening + $payments + $expenses + $transfers + $other];
        }

        $report->section(__('reports.yearly.funds'), [
            ['fund', __('reports.col.fund')], ['opening', __('reports.col.opening'), 'money'], ['payments', __('reports.col.payments'), 'money'],
            ['expenses', __('reports.col.expenses'), 'money'], ['transfers', __('reports.col.transfers'), 'money'], ['closing', __('reports.col.closing'), 'money'],
        ], $rows, ['fund' => __('reports.total')] + collect(['opening', 'payments', 'expenses', 'transfers', 'closing'])->mapWithKeys(fn ($k) => [$k => array_sum(array_column($rows, $k))])->all());
    }

    // ---- месечен отчет за таблото на входа (ЗУЕС чл. 23, ал. 1, т. 3а) --------------------------------------

    /**
     * What the board (управителят) posts at the entrance every month: the funds, the income by kind of fee, every expense of the month
     * and — in totals only, never names — how much is overdue. A notice on a wall is read by everyone, so no owner is named.
     */
    public function monthly(Building $building, CarbonImmutable $month): Report
    {
        $from = $month->startOfMonth();
        $to = $month->endOfMonth();
        $asOf = $to->isFuture() ? CarbonImmutable::today() : $to;

        $report = new Report(__('reports.monthly.title'), [$building->name, $from->translatedFormat('F Y')], $this->currency());
        $report->signatures = [__('reports.monthly.signature')];

        $this->fundSection($report, $building, $from, $to);

        ['income' => $income] = $this->incomeAndExpenses($building, $from, $to);
        $report->section(__('reports.income'), [['name', __('reports.col.item')], ['amount', __('reports.col.amount'), 'money']],
            collect($income)->map(fn ($v, $k) => ['name' => $k, 'amount' => $v])->values()->all(), ['name' => __('reports.total'), 'amount' => array_sum($income)]);

        // Every expense of the month, one line each (what was bought, from whom, on which document), netted with any voiding.
        $entries = FundTransaction::whereIn('fund_id', Fund::where('building_id', $building->id)->pluck('id'))
            ->whereDate('occurred_on', '>=', $from)->whereDate('occurred_on', '<=', $to)->whereIn('source_type', ['expense', 'expense_void'])
            ->orderBy('occurred_on')->orderBy('created_at')->get(['source_id', 'direction', 'amount_minor', 'occurred_on']);
        $expenses = Expense::with('category:id,name', 'supplier:id,name')->whereIn('id', $entries->pluck('source_id')->unique())->get()->keyBy('id');

        $rows = $entries->groupBy('source_id')->map(function ($group, $id) use ($expenses) {
            $expense = $expenses[$id] ?? null;

            return [
                'date' => $group->first()->occurred_on->toDateString(),
                'category' => $expense?->category?->name ?? __('reports.expense_other'),
                'supplier' => $expense?->supplier?->name,
                'document' => $expense?->document_number,
                'description' => $expense?->description,
                'amount' => $group->sum(fn ($e) => $e->direction === 'out' ? $e->amount_minor : -$e->amount_minor),
            ];
        })->filter(fn ($r) => $r['amount'] !== 0)->sortBy('date')->values()->all();

        $report->section(__('reports.expenses'), [
            ['date', __('reports.col.date'), 'date'], ['category', __('reports.col.category')], ['supplier', __('reports.col.supplier')],
            ['document', __('reports.col.document')], ['description', __('reports.col.description')], ['amount', __('reports.col.amount'), 'money'],
        ], $rows, ['description' => __('reports.total'), 'amount' => array_sum(array_column($rows, 'amount'))]);

        // Totals only: how many units owe, and how much (not who).
        ['rows' => $debtors, 'totals' => $totals] = $this->debtorRows($building, $asOf);
        $report->section(__('reports.monthly.debts', ['date' => $asOf->format('d.m.Y')]), [['name', __('reports.col.item')], ['value', __('reports.col.amount')]], [
            ['name' => __('reports.monthly.debtor_units'), 'value' => (string) count($debtors)],
            ['name' => __('reports.col.overdue'), 'value' => Report::display($totals['overdue'], 'money')],
        ]);

        return $report;
    }

    // ---- книга на етажната собственост (ЗУЕС чл. 7) -----------------------------------------------------------

    /**
     * The data the book of the етажна собственост holds, one line per unit, plus what is still missing (no declaration, a name
     * without three parts). This is a working copy for the board — the ministry sets the form of the book (чл. 7, ал. 7).
     * It names people, so only those who may see persons get it (чл. 7, ал. 4).
     */
    public function book(Building $building): Report
    {
        $today = CarbonImmutable::today();
        $report = new Report(__('reports.book.title'), [$building->name, __('reports.as_of', ['date' => $today->format('d.m.Y')])], $this->currency(), landscape: true);

        $units = Unit::where('building_id', $building->id)
            ->with(['type:id,name', 'entrance:id,name', 'ownerships.person:id,name,email,phone,address', 'occupancies.person:id,name', 'animals', 'absences'])
            ->orderBy('entrance_id')->orderByRaw('CAST(number AS UNSIGNED)')->orderBy('number')->get();

        $rows = $units->map(function (Unit $u) use ($today) {
            $owners = $u->ownerships->filter->isActive();
            $stays = fn (Occupancy $o) => $o->valid_to === null || $o->valid_to->gte($today);
            $household = $u->occupancies->filter(fn (Occupancy $o) => $stays($o) && in_array($o->kind, [OccupancyKind::OwnerResident, OccupancyKind::Family], true));
            $temporary = $u->occupancies->filter(fn (Occupancy $o) => in_array($o->kind, [OccupancyKind::Tenant, OccupancyKind::Other], true));
            $period = fn ($from, $to) => trim(($from ? $from->format('d.m.Y') : '').' – '.($to ? $to->format('d.m.Y') : ''), ' –');

            // toBase(): an empty Eloquent collection stays one after map(), and merging strings into it asks them for a key.
            $namesOf = fn ($rows) => $rows->map(fn ($o) => $o->person->name)->toBase();
            $names = $namesOf($owners)->merge($namesOf($household))->merge($namesOf($temporary))->unique();
            $remarks = array_filter([
                $u->declaration_filed_on ? null : __('reports.book.no_declaration'),
                ...$names->filter(fn ($n) => count(preg_split('/\s+/u', trim($n))) < 3)->map(fn ($n) => __('reports.book.short_name', ['name' => $n]))->values()->all(),
            ]);

            return [
                'unit' => $u->label(),
                'area' => $u->area !== null ? number_format((float) $u->area, 2, ',', ' ') : '',
                'parts' => number_format((float) $u->ideal_parts, 4, ',', ' '),
                'owners' => $owners->map(fn ($o) => $o->person->name.($o->person->email ? ' <'.$o->person->email.'>' : ''))->implode('; '),
                'household' => $household->map(fn ($o) => $o->person->name)->implode('; '),
                'temporary' => $temporary->map(fn ($o) => $o->person->name.' ('.$period($o->valid_from, $o->valid_to).')')->implode('; '),
                'absences' => $u->absences->map(fn ($a) => $period($a->from_on, $a->to_on))->implode('; '),
                'animals' => $u->animals->filter->isActive()->map(fn ($a) => $a->species->label().($a->name ? ' '.$a->name : '').($a->vet_passport_number ? ' №'.$a->vet_passport_number : ''))->implode('; '),
                'declaration' => $u->declaration_filed_on?->toDateString(),
                'remarks' => implode('; ', $remarks),
            ];
        })->all();

        return $report->section(__('reports.book.title'), [
            ['unit', __('reports.col.unit')], ['area', __('reports.book.area')], ['parts', __('reports.book.parts')], ['owners', __('reports.book.owners')],
            ['household', __('reports.book.household')], ['temporary', __('reports.book.temporary')], ['absences', __('reports.book.absences')],
            ['animals', __('reports.book.animals')], ['declaration', __('reports.book.declaration'), 'date'], ['remarks', __('reports.book.remarks')],
        ], $rows);
    }

    /** The dogs entered in the book — what the board passes on to the regional food-safety directorate and the municipality within 30 days (чл. 23, ал. 1, т. 9). */
    public function dogs(Building $building): Report
    {
        $report = new Report(__('reports.dogs.title'), [$building->name, __('reports.as_of', ['date' => today()->format('d.m.Y')])], $this->currency());

        $rows = Animal::whereHas('unit', fn ($q) => $q->where('building_id', $building->id))->where('species', AnimalSpecies::Dog)
            ->with('unit.type:id,name', 'unit.entrance:id,name', 'unit.ownerships.person:id,name')->orderBy('registered_on')->get()
            ->filter->isActive()
            ->map(fn (Animal $a) => [
                'unit' => $a->unit->label(), 'owner' => $a->unit->ownerships->filter->isActive()->map(fn ($o) => $o->person->name)->implode('; '),
                'name' => $a->name, 'passport' => $a->vet_passport_number, 'registered_on' => $a->registered_on?->toDateString(),
            ])->values()->all();

        return $report->section(__('reports.dogs.title'), [
            ['unit', __('reports.col.unit')], ['owner', __('reports.col.owner')], ['name', __('reports.book.animal_name')],
            ['passport', __('reports.dogs.passport')], ['registered_on', __('reports.dogs.registered'), 'date'],
        ], $rows);
    }

    // ---- годишен отчет за общото събрание -------------------------------------------------------------------

    public function yearly(Building $building, int $year): Report
    {
        $from = CarbonImmutable::create($year, 1, 1);
        $to = CarbonImmutable::create($year, 12, 31);
        $asOf = $to->isFuture() ? CarbonImmutable::today() : $to;

        $report = new Report(__('reports.yearly.title'), [$building->name, __('reports.yearly.year', ['year' => $year])], $this->currency(), landscape: true);

        // 1. Funds: opening, what came in and went out, closing.
        $this->fundSection($report, $building, $from, $to);

        // 2. Income by fee kind and expenses by category.
        ['income' => $income, 'expenses' => $expenses] = $this->incomeAndExpenses($building, $from, $to);
        $amountColumns = [['name', __('reports.col.item')], ['amount', __('reports.col.amount'), 'money']];
        $report->section(__('reports.income'), $amountColumns, collect($income)->map(fn ($v, $k) => ['name' => $k, 'amount' => $v])->values()->all(), ['name' => __('reports.total'), 'amount' => array_sum($income)]);
        $report->section(__('reports.expenses'), $amountColumns, collect($expenses)->map(fn ($v, $k) => ['name' => $k, 'amount' => $v])->values()->all(), ['name' => __('reports.total'), 'amount' => array_sum($expenses)]);

        // 3. Collection by month.
        ['rows' => $collection, 'totals' => $collectionTotals] = $this->collectionRows($building, $year);
        $report->section(__('reports.collection.title'), $this->collectionColumns(), $collection, $collectionTotals);

        // 4. Debtors at the end of the year.
        ['rows' => $debtors, 'totals' => $debtorTotals] = $this->debtorRows($building, $asOf);
        $report->section(__('reports.debtors.title').' — '.__('reports.as_of', ['date' => $asOf->format('d.m.Y')]), $this->debtorColumns(), $debtors, $debtors ? $debtorTotals : null);

        // 5. Who ran the building.
        $officers = BuildingOfficer::where('building_id', $building->id)->with('person:id,name,phone')->get()
            ->filter(fn ($o) => ($o->valid_from === null || $o->valid_from->lte($to)) && ($o->valid_to === null || $o->valid_to->gte($from)))
            ->map(fn ($o) => ['position' => $o->position->label(), 'name' => $o->person->name, 'phone' => $o->person->phone])->values()->all();
        if ($officers) {
            $report->section(__('reports.yearly.officers'), [['position', __('reports.col.position')], ['name', __('reports.col.owner')], ['phone', __('reports.col.phone')]], $officers);
        }

        return $report;
    }

    /** Years that have any activity, newest first (for the year picker). @return Collection<int, int> */
    public function years(): Collection
    {
        $years = Charge::query()->selectRaw('distinct substr(period, 1, 4) as y')->pluck('y')
            ->merge(FundTransaction::query()->get(['occurred_on'])->map(fn ($t) => $t->occurred_on->format('Y')))
            ->push(now()->format('Y'))->unique()->map(fn ($y) => (int) $y)->sortDesc()->values();

        return $years;
    }
}
