<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Fees\ChargeGenerator;
use App\Domain\Fees\RepairFundMinimum;
use App\Enums\SystemRole;
use App\Models\BankAccount;
use App\Models\Building;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** ЗУЕС чл. 50: the fund «Ремонт и обновяване» — a minimum contribution, spending on a decision, an account in the name of the property. */
class RepairFundRulesTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Fund $repair;

    private Fund $maintenance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->repair = Fund::where('building_id', $this->building->id)->where('kind', 'repair')->first();
            $this->maintenance = Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->first();
            // two units: 90 and 10 идеални части
            Unit::factory()->create(['building_id' => $this->building->id, 'number' => '1', 'ideal_parts' => 90]);
            Unit::factory()->create(['building_id' => $this->building->id, 'number' => '2', 'ideal_parts' => 10]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function platform(): User
    {
        $user = User::factory()->create(['is_platform_admin' => true]);

        return $user;
    }

    private function fee(int $totalMinor, string $kind = 'repair_fund'): FeeSchedule
    {
        return $this->inTenant($this->tenant, fn () => FeeSchedule::create([
            'building_id' => $this->building->id, 'fund_id' => $this->repair->id, 'name' => 'Ремонт и обновяване', 'kind' => $kind, 'calc_method' => 'split_by_ideal_parts',
            'amount_minor' => $totalMinor, 'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => true,
        ]));
    }

    private function setWage(string $euro): void
    {
        $this->actingAs($this->platform())->put('/app/admin/settings', ['minimum_wage' => $euro])->assertSessionHasNoErrors();
    }

    // ---- the minimum contribution ----------------------------------------------------------------------------

    public function test_the_platform_admin_sets_the_minimum_wage_and_nobody_else(): void
    {
        $this->assertNull(PlatformSettings::minimumWageMinor());
        $this->assertNull(RepairFundMinimum::minimumMinor());

        $this->setWage('620,20');
        $this->assertSame(62020, PlatformSettings::minimumWageMinor());
        $this->assertSame(620, RepairFundMinimum::minimumMinor(), '1 % of 620.20 is 6.20');

        $this->actingAs($this->platform())->put('/app/admin/settings', ['minimum_wage' => 'много'])->assertSessionHasErrors('minimum_wage');
        $this->actingAs($this->admin)->get('/app/admin/settings')->assertNotFound(); // the area does not show itself to others
        $this->actingAs($this->admin)->put('/app/admin/settings', ['minimum_wage' => '1'])->assertNotFound();

        $this->actingAs($this->platform())->put('/app/admin/settings', ['minimum_wage' => ''])->assertSessionHasNoErrors();
        $this->assertNull(PlatformSettings::minimumWageMinor(), 'cleared');
    }

    public function test_a_unit_whose_share_is_under_one_percent_of_the_minimum_wage_is_reported(): void
    {
        $this->setWage('620.20');   // minimum 6.20
        $fee = $this->fee(5000);    // 50.00 in all: 45.00 and 5.00

        $check = $this->inTenant($this->tenant, fn () => RepairFundMinimum::check($fee, '2026-03', app(ChargeGenerator::class)));

        $this->assertSame(620, $check['minimum_minor']);
        $this->assertSame(1, $check['count']);
        $this->assertCount(1, $check['units']);
    }

    public function test_nothing_is_reported_when_every_share_is_enough_the_wage_is_unset_or_it_is_another_fee(): void
    {
        $generator = fn (FeeSchedule $f) => $this->inTenant($this->tenant, fn () => RepairFundMinimum::check($f, '2026-03', app(ChargeGenerator::class)));

        $this->assertNull($generator($this->fee(5000)), 'no wage set: not checked');

        $this->setWage('620.20');
        $this->assertNull($generator($this->fee(10000)), '90.00 and 10.00 are both over 6.20');
        $this->assertNull($generator($this->fee(100, 'maintenance')), 'only the repair fund has this minimum');
    }

    public function test_saving_a_repair_fund_fee_below_the_minimum_warns_and_the_pages_say_so(): void
    {
        $this->setWage('620.20');
        $payload = ['building_id' => $this->building->id, 'fund_id' => $this->repair->id, 'name' => 'Ремонт и обновяване', 'kind' => 'repair_fund', 'calc_method' => 'split_by_ideal_parts',
            'amount' => '50.00', 'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => true];

        $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $payload)->assertSessionHasNoErrors()->assertSessionHas('warning');

        $schedule = $this->inTenant($this->tenant, fn () => FeeSchedule::firstOrFail());
        $this->actingAs($this->admin)->get($this->url("/fee-schedules/{$schedule->id}?period=".now()->format('Y-m')))->assertInertia(fn (Assert $p) => $p->where('below_minimum.count', 1)->where('below_minimum.minimum', '6.20'));

        $this->actingAs($this->admin)->postJson($this->url('/fee-schedules/preview'), [...$payload, 'period' => now()->format('Y-m')])->assertOk()->assertJsonPath('below_minimum.count', 1);

        $this->actingAs($this->admin)->put($this->url("/fee-schedules/{$schedule->id}"), [...$payload, 'amount' => '200.00'])->assertSessionMissing('warning');
    }

    // ---- spending the money of the fund ----------------------------------------------------------------------

    private function expense(array $o = [])
    {
        return $this->actingAs($this->admin)->post($this->url('/expenses'), [...[
            'building_id' => $this->building->id, 'fund_id' => $this->repair->id, 'category_id' => $this->inTenant($this->tenant, fn () => ExpenseCategory::firstOrFail()->id),
            'amount' => '100.00', 'incurred_on' => '2026-03-02',
        ], ...$o]);
    }

    public function test_the_repair_fund_is_spent_on_a_decision_or_an_urgent_repair(): void
    {
        $this->expense()->assertSessionHasErrors('decision_ref');

        $this->expense(['decision_ref' => 'ОС от 12.03.2026, т. 4'])->assertSessionHasNoErrors();
        $this->expense(['urgent_repair' => true, 'description' => 'Спукана тръба'])->assertSessionHasNoErrors();

        $rows = $this->inTenant($this->tenant, fn () => Expense::orderBy('created_at')->get());
        $this->assertSame(['ОС от 12.03.2026, т. 4', false], [$rows[0]->decision_ref, $rows[0]->urgent_repair]);
        $this->assertSame([null, true], [$rows[1]->decision_ref, $rows[1]->urgent_repair]);
    }

    public function test_the_current_fund_needs_no_decision(): void
    {
        $this->expense(['fund_id' => $this->maintenance->id])->assertSessionHasNoErrors();
    }

    public function test_an_expense_without_a_decision_is_marked_where_it_is_listed(): void
    {
        $this->inTenant($this->tenant, fn () => Expense::create([
            'building_id' => $this->building->id, 'fund_id' => $this->repair->id, 'category_id' => ExpenseCategory::firstOrFail()->id, 'amount_minor' => 5000,
            'currency' => 'EUR', 'incurred_on' => '2026-03-01', 'status' => 'approved',
        ])); // e.g. made from a bank statement, which does not ask for one

        $this->actingAs($this->admin)->get($this->url('/expenses'))->assertInertia(fn (Assert $p) => $p->where('expenses.data.0.missing_decision', true));

        $expense = $this->inTenant($this->tenant, fn () => Expense::firstOrFail());
        $this->inTenant($this->tenant, fn () => $expense->update(['decision_ref' => 'ОС, т. 2']));
        $this->actingAs($this->admin)->get($this->url('/expenses'))->assertInertia(fn (Assert $p) => $p->where('expenses.data.0.missing_decision', false));
    }

    public function test_the_expense_form_knows_which_funds_are_repair_funds(): void
    {
        $this->actingAs($this->admin)->get($this->url('/expenses/create'))->assertInertia(fn (Assert $p) => $p
            ->where('funds', fn ($funds) => collect($funds)->where('kind', 'repair')->count() === 1 && collect($funds)->where('kind', 'maintenance')->count() === 1));
    }

    // ---- the account ------------------------------------------------------------------------------------------

    private function account(array $o = [])
    {
        return $this->actingAs($this->admin)->post($this->url('/bank-accounts'), [...[
            'building_id' => $this->building->id, 'bank_name' => 'Банка ДСК', 'iban' => 'BG80BNBG96611020345678', 'account_holder' => 'ЕС бл. 12', 'parser_key' => 'generic_csv',
        ], ...$o]);
    }

    public function test_an_account_says_in_whose_name_it_is_and_the_list_warns_when_it_is_not_the_property(): void
    {
        $this->account(['holder_kind' => 'property'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get($this->url('/bank-accounts'))->assertInertia(fn (Assert $p) => $p
            ->where('accounts.0.holder_kind', 'property')->where('accounts.0.holder_ok', true)->where('accounts.0.shares_building', true));

        $this->account(['holder_kind' => 'moon', 'iban' => 'BG18RZBB91550123456789'])->assertSessionHasErrors('holder_kind');
    }

    public function test_an_account_with_no_or_another_holder_is_flagged(): void
    {
        $this->account()->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get($this->url('/bank-accounts'))->assertInertia(fn (Assert $p) => $p->where('accounts.0.holder_ok', false));

        $account = $this->inTenant($this->tenant, fn () => BankAccount::firstOrFail());
        $this->actingAs($this->admin)->put($this->url("/bank-accounts/{$account->id}"), [
            'building_id' => $this->building->id, 'bank_name' => 'Банка ДСК', 'iban' => 'BG80BNBG96611020345678', 'account_holder' => 'Иван Петров', 'holder_kind' => 'other', 'parser_key' => 'generic_csv',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get($this->url('/bank-accounts'))->assertInertia(fn (Assert $p) => $p->where('accounts.0.holder_kind', 'other')->where('accounts.0.holder_ok', false));

        $this->actingAs($this->admin)->get($this->url("/bank-accounts/{$account->id}/edit"))->assertInertia(fn (Assert $p) => $p->where('account.holder_kind', 'other')->has('holder_kinds', 3));
    }

    public function test_people_without_the_right_cannot_change_the_account(): void
    {
        $viewer = $this->addMember($this->tenant, SystemRole::Owner);
        $this->actingAs($viewer)->post($this->url('/bank-accounts'), ['building_id' => $this->building->id])->assertForbidden();
    }
}
