<?php

namespace Tests\Feature\Tenancy;

use App\Enums\ChargeStatus;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Charge;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** «Най-големи длъжници» on the dashboard: the units that owe the most that is overdue. */
class DashboardDebtorsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, fn () => $this->building = Building::factory()->create());
    }

    private function unit(string $number, ?string $owner = null): Unit
    {
        return $this->inTenant($this->tenant, function () use ($number, $owner) {
            $unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => $number]);

            if ($owner) {
                Ownership::create(['unit_id' => $unit->id, 'person_id' => Person::factory()->create(['name' => $owner])->id, 'share_numerator' => 1, 'share_denominator' => 1, 'valid_from' => '2020-01-01']);
            }

            return $unit;
        });
    }

    private function charge(Unit $unit, string $due, int $minor, int $paid = 0, ChargeStatus $status = ChargeStatus::Open): void
    {
        $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $unit->id, 'period' => substr($due, 0, 7), 'description' => 'Такса', 'amount_minor' => $minor,
            'paid_minor' => $paid, 'currency' => 'EUR', 'due_date' => $due, 'status' => $status, 'generated_at' => now(),
        ]));
    }

    private function props(?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin)->get("/app/t/{$this->tenant->slug}")->assertOk()->viewData('page')['props'];
    }

    public function test_the_biggest_overdue_debts_come_first_and_only_overdue_unpaid_money_counts(): void
    {
        $small = $this->unit('1', 'Мария Петрова');
        $big = $this->unit('2', 'Иван Георгиев');
        $none = $this->unit('3');

        $this->charge($small, '2020-01-10', 3000);
        $this->charge($big, '2020-01-10', 5000, paid: 2000, status: ChargeStatus::Partial);   // 30.00 left
        $this->charge($big, '2020-02-10', 1000);                                            // 40.00 in all, over two charges
        $this->charge($none, '2099-01-10', 99999);                                          // not due yet
        $this->charge($none, '2020-01-10', 99999, paid: 99999, status: ChargeStatus::Paid);  // paid
        $this->charge($none, '2020-01-10', 99999, status: ChargeStatus::Void);               // cancelled

        $top = $this->props()['stats']['top_debtors'];

        $this->assertCount(2, $top);
        $this->assertSame($big->id, $top[0]['id']);
        $this->assertSame('40.00', $top[0]['amount']);
        $this->assertSame(2, $top[0]['charges']);
        $this->assertSame('2020-01-10', $top[0]['since']);
        $this->assertSame('Иван Георгиев', $top[0]['owners']);
        $this->assertSame('30.00', $top[1]['amount']);
    }

    public function test_only_the_five_biggest_are_named(): void
    {
        foreach (range(1, 7) as $i) {
            $this->charge($this->unit((string) $i), '2020-01-10', $i * 1000);
        }

        $top = $this->props()['stats']['top_debtors'];

        $this->assertCount(5, $top);
        $this->assertSame(['70.00', '60.00', '50.00', '40.00', '30.00'], array_column($top, 'amount'));
    }

    public function test_nobody_who_may_not_see_charges_gets_the_list(): void
    {
        $this->charge($this->unit('1', 'Мария Петрова'), '2020-01-10', 3000);

        $owner = $this->addMember($this->tenant, SystemRole::Owner);

        $this->actingAs($owner)->get("/app/t/{$this->tenant->slug}")->assertInertia(fn (Assert $p) => $p->missing('stats.top_debtors'));
    }

    public function test_another_organizations_debtors_are_not_listed(): void
    {
        $other = $this->createTenant(User::factory()->create());
        $this->inTenant($other, function () {
            $building = Building::factory()->create();
            $unit = Unit::factory()->create(['building_id' => $building->id, 'number' => '9']);
            Charge::create(['building_id' => $building->id, 'unit_id' => $unit->id, 'period' => '2020-01', 'description' => 'Такса', 'amount_minor' => 77700, 'currency' => 'EUR',
                'due_date' => '2020-01-10', 'status' => ChargeStatus::Open, 'generated_at' => now()]);
        });

        $this->assertSame([], $this->props()['stats']['top_debtors']);
    }

    public function test_the_overdue_figure_opens_exactly_the_charges_it_adds_up(): void
    {
        $unit = $this->unit('1');
        $this->charge($unit, '2020-01-10', 3000);                                                // overdue
        $this->charge($unit, '2020-02-10', 5000, paid: 2000, status: ChargeStatus::Partial);     // overdue, part-paid
        $this->charge($unit, '2099-01-10', 4000);                                                // not due yet
        $this->charge($unit, '2020-03-10', 7000, paid: 7000, status: ChargeStatus::Paid);        // paid
        $this->charge($unit, '2020-04-10', 8000, status: ChargeStatus::Void);                    // cancelled

        $url = "/app/t/{$this->tenant->slug}/charges";

        $this->actingAs($this->admin)->get("$url?period=all&overdue=1")->assertInertia(fn (Assert $p) => $p
            ->where('filters.overdue', true)->has('charges.data', 2)->where('totals.outstanding', '60.00'));

        // Without the filter, all five are listed.
        $this->actingAs($this->admin)->get("$url?period=all")->assertInertia(fn (Assert $p) => $p->where('filters.overdue', false)->has('charges.data', 5));
    }

    public function test_the_owed_figure_opens_the_open_and_part_paid_charges_together(): void
    {
        $unit = $this->unit('1');
        $this->charge($unit, '2020-01-10', 3000);
        $this->charge($unit, '2020-02-10', 5000, paid: 2000, status: ChargeStatus::Partial);
        $this->charge($unit, '2099-01-10', 4000);
        $this->charge($unit, '2020-03-10', 7000, paid: 7000, status: ChargeStatus::Paid);
        $this->charge($unit, '2020-04-10', 8000, status: ChargeStatus::Void);

        $this->actingAs($this->admin)->get("/app/t/{$this->tenant->slug}/charges?period=all&status=unpaid")
            ->assertInertia(fn (Assert $p) => $p->has('charges.data', 3)->where('totals.outstanding', '100.00'));

        // The dashboard's figure is the same 100.00.
        $this->assertSame('100.00', $this->props()['stats']['outstanding']);
    }
}
