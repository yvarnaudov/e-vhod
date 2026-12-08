<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Expenses\ExpenseService;
use App\Domain\Payments\PaymentService;
use App\Domain\Reports\Report;
use App\Domain\Reports\ReportService;
use App\Enums\ChargeStatus;
use App\Enums\OfficerPosition;
use App\Enums\PaymentMethod;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Charge;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * One small, hand-checkable scenario (all dates in 2026):
 *   maintenance fund opens with 100.00
 *   Jan charge 50.00 (due 10.01) paid in full on 15.01        Feb charge 50.00 (due 10.02) unpaid
 *   Mar charge 30.00 (due 10.03) paid 10.00 on 15.03
 *   expenses paid: 40.00 "Ремонт" on 20.01, 25.00 "Почистване" on 05.02
 */
class ReportsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Unit $unit;

    private Fund $maintenance;

    private Fund $repair;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());

        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->maintenance = Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->first();
            $this->repair = Fund::where('building_id', $this->building->id)->where('kind', 'repair')->first();
            $this->maintenance->update(['opening_balance_minor' => 10000]);

            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '5']);
            $owner = Person::factory()->create(['name' => 'Иван Петров', 'phone' => '0888111222']);
            Ownership::create(['unit_id' => $this->unit->id, 'person_id' => $owner->id, 'share_numerator' => 1, 'share_denominator' => 1]);

            $schedule = FeeSchedule::create([
                'building_id' => $this->building->id, 'fund_id' => $this->maintenance->id, 'name' => 'Поддръжка', 'kind' => 'maintenance',
                'calc_method' => 'fixed_per_unit', 'amount_minor' => 5000, 'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 10,
                'applies_to' => 'all_units', 'active' => false,
            ]);
            foreach ([['2026-01', 5000], ['2026-02', 5000], ['2026-03', 3000]] as [$period, $minor]) {
                Charge::create([
                    'building_id' => $this->building->id, 'unit_id' => $this->unit->id, 'fee_schedule_id' => $schedule->id, 'period' => $period,
                    'description' => "Поддръжка $period", 'amount_minor' => $minor, 'currency' => 'EUR', 'due_date' => "$period-10", 'status' => ChargeStatus::Open, 'generated_at' => now(),
                ]);
            }

            $payments = app(PaymentService::class);
            $payments->record($this->unit, 5000, PaymentMethod::BankTransfer, CarbonImmutable::parse('2026-01-15'), $this->admin, [], [Charge::where('period', '2026-01')->value('id') => 5000]);
            $payments->record($this->unit, 1000, PaymentMethod::Cash, CarbonImmutable::parse('2026-03-15'), $this->admin, [], [Charge::where('period', '2026-03')->value('id') => 1000]);

            $expenses = app(ExpenseService::class);
            foreach ([['Ремонт', 4000, '2026-01-20'], ['Почистване', 2500, '2026-02-05']] as [$category, $minor, $on]) {
                $expenses->create([
                    'building_id' => $this->building->id, 'fund_id' => $this->maintenance->id, 'category_id' => ExpenseCategory::where('name', $category)->value('id'),
                    'amount_minor' => $minor, 'incurred_on' => $on,
                ], $this->admin, $on);
            }
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function report(callable $build): Report
    {
        return $this->inTenant($this->tenant, fn () => $build(app(ReportService::class)));
    }

    private function d(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    public function test_cash_book_lists_opening_movements_and_closing_balance_per_fund(): void
    {
        $report = $this->report(fn ($s) => $s->cashBook($this->building, null, $this->d('2026-01-01'), $this->d('2026-03-31')));

        $maintenance = collect($report->sections)->firstWhere('title', $this->maintenance->name);
        $this->assertSame(10000, $maintenance['rows'][0]['balance']);                       // opening row
        $this->assertCount(1 + 4, $maintenance['rows']);                                     // 2 payments + 2 expenses
        $this->assertSame(['in' => 6000, 'out' => 6500, 'balance' => 9500], array_intersect_key($maintenance['totals'], array_flip(['in', 'out', 'balance'])));
        $this->assertSame([10000, 15000, 11000, 8500, 9500], array_column($maintenance['rows'], 'balance')); // running balance in date order

        $repair = collect($report->sections)->firstWhere('title', $this->repair->name);
        $this->assertSame(0, $repair['totals']['balance']);
    }

    public function test_cash_book_opening_balance_carries_everything_before_the_period(): void
    {
        $report = $this->report(fn ($s) => $s->cashBook($this->building, $this->maintenance, $this->d('2026-02-01'), $this->d('2026-02-28')));

        $section = $report->sections[0];
        $this->assertCount(1, $report->sections);
        $this->assertSame(11000, $section['rows'][0]['balance']);   // 100 + 50 paid - 40 spent in January
        $this->assertSame(8500, $section['totals']['balance']);     // minus the 25 spent on 05.02
    }

    public function test_income_and_expenses_by_kind_and_category(): void
    {
        $report = $this->report(fn ($s) => $s->incomeExpense($this->building, $this->d('2026-01-01'), $this->d('2026-03-31')));

        [$income, $expenses, $result] = $report->sections;
        $this->assertSame([['name' => 'Поддръжка и управление', 'amount' => 6000]], $income['rows']);
        $this->assertEqualsCanonicalizing([['name' => 'Ремонт', 'amount' => 4000], ['name' => 'Почистване', 'amount' => 2500]], $expenses['rows']);
        $this->assertSame(6000, $income['totals']['amount']);
        $this->assertSame(6500, $expenses['totals']['amount']);
        $this->assertSame(-500, $result['rows'][0]['amount']);
    }

    public function test_voided_payments_and_expenses_net_out_of_the_period(): void
    {
        $this->inTenant($this->tenant, function () {
            app(PaymentService::class)->void(Payment::where('amount_minor', 1000)->firstOrFail(), 'грешка');
        });

        $report = $this->report(fn ($s) => $s->incomeExpense($this->building, $this->d('2026-01-01'), $this->d('2026-12-31')));
        $this->assertSame(5000, $report->sections[0]['totals']['amount']); // the voided 10.00 no longer counts (reversal is dated today, inside the range)
    }

    public function test_items_that_net_to_zero_are_not_listed(): void
    {
        $this->inTenant($this->tenant, function () {
            $expenses = app(ExpenseService::class);
            $expense = $expenses->create([
                'building_id' => $this->building->id, 'fund_id' => $this->maintenance->id, 'category_id' => ExpenseCategory::where('name', 'Застраховка')->value('id'),
                'amount_minor' => 900, 'incurred_on' => '2026-02-10',
            ], $this->admin, '2026-02-10');
            $expenses->void($expense, 'сгрешен');
        });

        // The reversal is dated today, so a range that covers both days nets it to zero.
        $names = array_column($this->report(fn ($s) => $s->incomeExpense($this->building, $this->d('2026-01-01'), CarbonImmutable::today()))->sections[1]['rows'], 'name');
        $this->assertNotContains('Застраховка', $names);
        $this->assertContains('Ремонт', $names);
    }

    public function test_debtors_are_aged_by_days_overdue(): void
    {
        $report = $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-04-30')));
        $row = $report->sections[0]['rows'][0];

        $this->assertCount(1, $report->sections[0]['rows']);
        $this->assertSame('Иван Петров', $row['owner']);
        $this->assertSame('0888111222', $row['phone']);
        $this->assertSame(5000, $row['d61_90']);   // Feb: due 10.02, 79 days late
        $this->assertSame(2000, $row['d31_60']);   // Mar: 20.00 left, due 10.03, 51 days late
        $this->assertSame(7000, $row['overdue']);
        $this->assertSame(7000, $report->sections[0]['totals']['overdue']);
    }

    public function test_debtors_as_of_a_past_date_reproduce_what_was_owed_then(): void
    {
        // 20.02: January was paid on 15.01, February is 10 days late, March does not exist yet.
        $row = $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-02-20')))->sections[0]['rows'][0];
        $this->assertSame(5000, $row['d1_30']);
        $this->assertSame(5000, $row['overdue']);

        // 13.03: the 15.03 payment had not happened yet, so March is fully open (3 days late); February is 31 days late.
        $row = $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-03-13')))->sections[0]['rows'][0];
        $this->assertSame(3000, $row['d1_30']);
        $this->assertSame(5000, $row['d31_60']);

        // 01.01.2026: January is not due yet -> nobody is overdue.
        $this->assertSame([], $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-01-05')))->sections[0]['rows']);
        $this->assertSame([], $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-01-20')))->sections[0]['rows']);
    }

    public function test_a_payment_voided_later_still_counts_as_paid_at_an_earlier_date(): void
    {
        $this->inTenant($this->tenant, function () {
            app(PaymentService::class)->void(Payment::where('amount_minor', 5000)->firstOrFail(), 'по-късно анулирано');
        });

        // The void happens "now": looking back (20.01, even 30.04) the payment still counted, from tomorrow on January is open again.
        $this->assertSame([], $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-01-20')))->sections[0]['rows']);
        $this->assertSame(7000, $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-04-30')))->sections[0]['rows'][0]['overdue']);
        $this->assertSame(12000, $this->report(fn ($s) => $s->debtors($this->building, CarbonImmutable::today()->addDay()))->sections[0]['rows'][0]['overdue']);
    }

    public function test_debtors_minimum_and_advance_columns(): void
    {
        $this->assertCount(0, $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-04-30'), 7001))->sections[0]['rows']);
        $this->assertCount(1, $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-04-30'), 7000))->sections[0]['rows']);

        $this->inTenant($this->tenant, fn () => Payment::query()->where('amount_minor', 1000)->update(['unallocated_minor' => 300]));
        $this->assertSame(300, $this->report(fn ($s) => $s->debtors($this->building, $this->d('2026-04-30')))->sections[0]['rows'][0]['credit']);
    }

    public function test_collection_rate_by_month(): void
    {
        $section = $this->report(fn ($s) => $s->collection($this->building, 2026))->sections[0];

        $this->assertSame(['01.2026', '02.2026', '03.2026'], array_column($section['rows'], 'period'));
        $this->assertEquals([100.0, 0.0, 1000 / 3000 * 100], array_column($section['rows'], 'rate'));
        $this->assertSame(['charged' => 13000, 'paid' => 6000, 'outstanding' => 7000], array_intersect_key($section['totals'], array_flip(['charged', 'paid', 'outstanding'])));
        $this->assertEqualsWithDelta(6000 / 13000 * 100, $section['totals']['rate'], 0.0001);

        $this->assertSame([], $this->report(fn ($s) => $s->collection($this->building, 2025))->sections[0]['rows']);
    }

    public function test_yearly_report_combines_funds_income_expenses_collection_debtors_and_officers(): void
    {
        $this->inTenant($this->tenant, fn () => BuildingOfficer::create([
            'building_id' => $this->building->id, 'person_id' => Person::factory()->create(['name' => 'Мария Георгиева'])->id,
            'position' => OfficerPosition::Chairman, 'valid_from' => '2025-06-01',
        ]));

        $report = $this->report(fn ($s) => $s->yearly($this->building, 2026));
        $titles = array_column($report->sections, 'title');

        $this->assertCount(6, $titles);
        $funds = $report->sections[0];
        $this->assertSame([10000, 6000, -6500, 0, 9500], array_values(array_diff_key($funds['rows'][0], array_flip(['fund']))));
        $this->assertSame(9500, $funds['totals']['closing']);
        $this->assertSame('Мария Георгиева', end($report->sections)['rows'][0]['name']);
        $this->assertTrue($report->landscape);
    }

    public function test_other_tenants_data_never_leaks_into_reports(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->inTenant($other, function () {
            $building = Building::factory()->create();
            $unit = Unit::factory()->create(['building_id' => $building->id, 'unit_type_id' => UnitType::first()->id]);
            Charge::create([
                'building_id' => $building->id, 'unit_id' => $unit->id, 'period' => '2026-02', 'description' => 'x', 'amount_minor' => 99900,
                'currency' => 'EUR', 'due_date' => '2026-02-10', 'status' => ChargeStatus::Open, 'generated_at' => now(),
            ]);
        });

        $this->assertSame(7000, $this->report(fn ($s) => $s->debtors(null, $this->d('2026-04-30')))->sections[0]['totals']['overdue']);
        $this->assertSame(13000, $this->report(fn ($s) => $s->collection(null, 2026))->sections[0]['totals']['charged']);

        $foreign = $this->inTenant($other, fn () => Building::first());
        $this->actingAs($this->admin)->get($this->url("/reports/yearly?building_id={$foreign->id}"))->assertSessionHasErrors('building_id');
    }

    // ---- HTTP ---------------------------------------------------------------------------------------------

    public function test_report_pages_render_with_formatted_cells(): void
    {
        $this->actingAs($this->admin)->get($this->url('/reports'))->assertInertia(fn (Assert $p) => $p->has('reports', 8));

        $this->actingAs($this->admin)->get($this->url("/reports/cash-book?building_id={$this->building->id}&from=2026-01-01&to=2026-03-31"))
            ->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Tenant/Reports/Show')
            ->where('title', 'Касова книга')
            ->where('sections.0.totals.balance', '95,00')
            ->where('sections.0.rows.1.date', '15.01.2026')
            ->where('pdf_allowed', false));

        foreach (['income-expense', 'debtors', 'collection', 'yearly'] as $type) {
            $this->actingAs($this->admin)->get($this->url("/reports/$type?building_id={$this->building->id}&year=2026&as_of=2026-04-30"))->assertOk();
        }
        $this->actingAs($this->admin)->get($this->url('/reports/nope'))->assertNotFound();
        $this->actingAs($this->admin)->get($this->url('/reports/cash-book?from=2026-05-01&to=2026-01-01'))->assertSessionHasErrors('to');
    }

    public function test_csv_export_is_complete_and_machine_readable(): void
    {
        $response = $this->actingAs($this->admin)->get($this->url("/reports/debtors?building_id={$this->building->id}&as_of=2026-04-30&format=csv"));

        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('attachment; filename="debtors-', $response->headers->get('content-disposition'));

        $csv = $response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"Длъжници"', $csv);
        $this->assertStringContainsString('"Иван Петров"', $csv);
        $this->assertStringContainsString('"70.00"', $csv);   // raw decimal, not the Bulgarian display format
        $this->assertStringContainsString(';', $csv);

        $collection = $this->actingAs($this->admin)->get($this->url('/reports/collection?year=2026&format=csv'))->getContent();
        $this->assertStringContainsString('"33.3"', $collection);
    }

    public function test_pdf_is_a_paid_feature(): void
    {
        $url = $this->url("/reports/yearly?building_id={$this->building->id}&year=2026&format=pdf");

        $this->actingAs($this->admin)->from($this->url('/reports'))->get($url)->assertRedirect($this->url('/reports'))->assertSessionHas('error');

        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);
        $response = $this->actingAs($this->admin)->get($url);

        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertGreaterThan(2000, strlen($response->getContent()));

        $this->actingAs($this->admin)->get($this->url('/reports/debtors?format=pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_csv_and_screen_stay_free(): void
    {
        $this->assertSame('free', $this->tenant->fresh()->plan->code);
        $this->actingAs($this->admin)->get($this->url('/reports/collection?format=csv'))->assertOk();
        $this->actingAs($this->admin)->get($this->url('/reports/collection'))->assertOk();
    }

    public function test_permissions(): void
    {
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $board = $this->addMember($this->tenant, SystemRole::Board);
        $owner = $this->addMember($this->tenant, SystemRole::Owner);

        $this->actingAs($cashier)->get($this->url('/reports/debtors'))->assertOk();
        $this->actingAs($board)->get($this->url('/reports/yearly'))->assertOk();
        $this->actingAs($owner)->get($this->url('/reports'))->assertForbidden();
        $this->actingAs($owner)->get($this->url('/reports/debtors?format=csv'))->assertForbidden();
    }

    public function test_formatting_helpers(): void
    {
        $this->assertSame('1 234,50', Report::display(123450, 'money'));
        $this->assertSame('-0,05', Report::display(-5, 'money'));
        $this->assertSame('33,3 %', Report::display(33.333, 'percent'));
        $this->assertSame('05.03.2026', Report::display('2026-03-05', 'date'));
        $this->assertSame('', Report::display(null, 'money'));
        $this->assertSame('1234.50', Report::raw(123450, 'money'));
        $this->assertSame('33.3', Report::raw(33.333, 'percent'));
    }

    public function test_monthly_report_shows_funds_income_every_expense_and_only_totals_of_debts(): void
    {
        $report = $this->report(fn ($s) => $s->monthly($this->building, $this->d('2026-01-01')));

        $this->assertSame([$this->building->name, 'януари 2026'], $report->subtitle);
        $this->assertSame(['Председател на управителния съвет (управител)'], $report->signatures);

        $funds = $report->sections[0];
        $this->assertSame(['opening' => 10000, 'payments' => 5000, 'expenses' => -4000, 'closing' => 11000], array_intersect_key($funds['totals'], array_flip(['opening', 'payments', 'expenses', 'closing'])));

        $this->assertSame(5000, $report->sections[1]['totals']['amount'], 'income of January');

        $expenses = $report->sections[2];
        $this->assertCount(1, $expenses['rows']);
        $this->assertSame(['date' => '2026-01-20', 'category' => 'Ремонт', 'amount' => 4000], array_intersect_key($expenses['rows'][0], array_flip(['date', 'category', 'amount'])));
        $this->assertSame(4000, $expenses['totals']['amount']);

        // January is paid in full; February was due on 10.02 and is unpaid at the end of February.
        $february = $this->report(fn ($s) => $s->monthly($this->building, $this->d('2026-02-01')));
        $debts = $february->sections[3];
        $this->assertSame('1', $debts['rows'][0]['value']);
        $this->assertSame('50,00', $debts['rows'][1]['value']);
        $this->assertStringNotContainsString('Иван Петров', json_encode($february->sections, JSON_UNESCAPED_UNICODE), 'a notice on a wall names nobody');
        $this->assertSame([2500], array_column($february->sections[2]['rows'], 'amount'));
    }

    public function test_a_voided_expense_shows_as_a_negative_line_in_the_month_it_was_voided(): void
    {
        $this->inTenant($this->tenant, function () {
            $expense = Expense::where('amount_minor', 2500)->firstOrFail();
            app(ExpenseService::class)->void($expense, 'сгрешен документ');
        });

        // February, as it was posted at the time, is not rewritten ...
        $february = $this->report(fn ($s) => $s->monthly($this->building, $this->d('2026-02-01')));
        $this->assertSame([2500], array_column($february->sections[2]['rows'], 'amount'));

        // ... the correction is in the month of the voiding.
        $now = $this->report(fn ($s) => $s->monthly($this->building, CarbonImmutable::today()));
        $this->assertSame([-2500], array_column($now->sections[2]['rows'], 'amount'));
        $this->assertSame(-2500, $now->sections[2]['totals']['amount']);
    }

    public function test_monthly_report_page_csv_and_a_pdf_that_is_free_on_every_plan(): void
    {
        $this->assertSame('free', $this->tenant->fresh()->plan->code);
        $base = "/reports/monthly?building_id={$this->building->id}&month=2026-01";

        $this->actingAs($this->admin)->get($this->url($base))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('type', 'monthly')->where('pdf_allowed', true)->where('values.month', '2026-01')->has('sections', 4));

        $csv = $this->actingAs($this->admin)->get($this->url($base.'&format=csv'))->assertOk()->getContent();
        $this->assertStringContainsString('"Месечен отчет за приходите и разходите"', $csv);

        $pdf = $this->actingAs($this->admin)->get($this->url($base.'&format=pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->actingAs($this->admin)->get($this->url("/reports/yearly?building_id={$this->building->id}&year=2026&format=pdf"))->assertRedirect()->assertSessionHas('error'); // the other PDFs stay paid
        $this->actingAs($this->admin)->get($this->url($base.'x'))->assertSessionHasErrors('month');
    }

    public function test_monthly_report_defaults_to_the_month_that_has_just_ended(): void
    {
        CarbonImmutable::setTestNow('2026-03-02');
        Carbon::setTestNow('2026-03-02');

        $this->actingAs($this->admin)->get($this->url("/reports/monthly?building_id={$this->building->id}"))->assertInertia(fn (Assert $p) => $p->where('values.month', '2026-02'));

        // 31 March minus one month must not overflow into March again.
        Carbon::setTestNow('2026-03-31');
        $this->actingAs($this->admin)->get($this->url("/reports/monthly?building_id={$this->building->id}"))->assertInertia(fn (Assert $p) => $p->where('values.month', '2026-02'));
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }
}
