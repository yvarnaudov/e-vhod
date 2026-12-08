<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Fees\ChargeGenerator;
use App\Enums\CalcMethod;
use App\Enums\FeeKind;
use App\Models\Building;
use App\Models\Charge;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Occupancy;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** ЗУЕС чл. 51 (and чл. 50, ал. 2): how the costs of management and maintenance are split. */
class CostAllocationTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    /** @var list<Unit> */
    private array $units = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            foreach (['1', '2', '3'] as $n) {
                $this->units[] = Unit::factory()->create(['building_id' => $this->building->id, 'number' => $n, 'ideal_parts' => 100 / 3]);
            }
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function payload(array $o = []): array
    {
        return [
            'building_id' => $this->building->id,
            'fund_id' => $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->value('id')),
            'name' => 'Поддръжка', 'kind' => 'maintenance', 'calc_method' => 'fixed_per_resident', 'amount' => '5.00', 'frequency' => 'monthly',
            'starts_on' => '2026-01-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => true, ...$o,
        ];
    }

    private function schedule(array $o = []): FeeSchedule
    {
        return $this->inTenant($this->tenant, fn () => FeeSchedule::create([
            'building_id' => $this->building->id,
            'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->value('id'),
            'name' => 'Поддръжка', 'kind' => 'maintenance', 'calc_method' => 'fixed_per_resident', 'amount_minor' => 500, 'frequency' => 'monthly',
            'starts_on' => '2026-01-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => true, ...$o,
        ]));
    }

    private function amounts(FeeSchedule $schedule, string $period = '2026-03'): array
    {
        $this->inTenant($this->tenant, fn () => app(ChargeGenerator::class)->generate($schedule->fresh(), $period));

        return $this->inTenant($this->tenant, fn () => Charge::where('period', $period)->pluck('amount_minor', 'unit_id')->all());
    }

    private function live(Unit $unit, string $kind = 'owner_resident', array $o = []): Occupancy
    {
        return $this->inTenant($this->tenant, fn () => Occupancy::create(['unit_id' => $unit->id, 'person_id' => Person::factory()->create()->id, 'kind' => $kind, 'valid_from' => '2025-01-01', ...$o]));
    }

    public function test_the_law_allows_per_person_ideal_parts_or_per_unit_for_management_costs_and_never_area(): void
    {
        foreach ([FeeKind::Maintenance, FeeKind::Elevator, FeeKind::Cleaning, FeeKind::ElectricityCommon] as $kind) {
            $allowed = $kind->allowedMethods();
            $this->assertNotContains(CalcMethod::PerArea, $allowed, $kind->value);
            $this->assertNotContains(CalcMethod::SplitByArea, $allowed, $kind->value);
            $this->assertContains(CalcMethod::SplitByResidents, $allowed);
            $this->assertContains(CalcMethod::SplitByIdealParts, $allowed);
            $this->assertContains(CalcMethod::SplitEqual, $allowed);
        }

        $this->assertSame([CalcMethod::SplitByIdealParts], FeeKind::RepairFund->allowedMethods());
        $this->assertSame(CalcMethod::cases(), FeeKind::Custom->allowedMethods(), 'fees the law does not regulate are free');
        $this->assertSame(CalcMethod::cases(), FeeKind::Special->allowedMethods());
    }

    public function test_an_area_based_management_fee_is_refused_but_a_custom_fee_may_use_area(): void
    {
        $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload(['calc_method' => 'split_by_area']))->assertSessionHasErrors('calc_method');
        $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload(['calc_method' => 'per_area', 'kind' => 'cleaning']))->assertSessionHasErrors('calc_method');
        $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload(['calc_method' => 'split_by_area', 'kind' => 'custom']))->assertSessionHasNoErrors();
        $this->assertSame(1, FeeSchedule::withoutGlobalScopes()->count());
    }

    public function test_the_repair_fund_follows_the_ideal_parts(): void
    {
        $repair = $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->where('kind', 'repair')->value('id'));

        $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload(['kind' => 'repair_fund', 'fund_id' => $repair, 'calc_method' => 'split_equal']))->assertSessionHasErrors('calc_method');
        $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload(['kind' => 'repair_fund', 'fund_id' => $repair, 'calc_method' => 'split_by_ideal_parts']))->assertSessionHasNoErrors();
    }

    public function test_a_way_other_than_per_person_needs_the_decision_of_the_assembly(): void
    {
        foreach (['split_by_ideal_parts', 'split_equal', 'fixed_per_unit'] as $method) {
            $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload(['calc_method' => $method]))->assertSessionHasErrors('decision_ref');
        }

        foreach (['fixed_per_resident', 'split_by_residents'] as $method) {
            $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload(['calc_method' => $method, 'name' => $method]))->assertSessionHasNoErrors();
        }

        $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload(['calc_method' => 'split_equal', 'decision_ref' => 'ОС от 12.03.2026, т. 3', 'name' => 'Поравно']))->assertSessionHasNoErrors();
        $this->assertSame('ОС от 12.03.2026, т. 3', FeeSchedule::withoutGlobalScopes()->where('name', 'Поравно')->value('decision_ref'));
    }

    public function test_the_form_gets_the_allowed_methods_and_the_ones_that_need_a_decision(): void
    {
        $this->actingAs($this->admin)->get($this->url('/fee-schedules/create'))->assertInertia(fn (Assert $p) => $p
            ->where('allowed_methods.repair_fund', ['split_by_ideal_parts'])
            ->where('decision_methods.maintenance', fn ($v) => collect($v)->contains('split_equal') && ! collect($v)->contains('split_by_residents') && ! collect($v)->contains('split_by_area'))
            ->where('decision_methods.custom', []));
    }

    public function test_an_unoccupied_unit_pays_as_one_person(): void
    {
        $this->live($this->units[0]);
        $this->live($this->units[0], 'family');
        $amounts = $this->amounts($this->schedule());

        $this->assertSame([1000, 500, 500], array_values($amounts));
    }

    public function test_a_total_split_by_residents_counts_an_empty_unit_as_one(): void
    {
        $this->live($this->units[0]);
        $this->live($this->units[0], 'family');
        $this->live($this->units[1]);
        // units[2] is empty → 1 person; 4 persons share 100.00
        $amounts = $this->amounts($this->schedule(['calc_method' => 'split_by_residents', 'amount_minor' => 10000]));

        $this->assertSame([5000, 2500, 2500], array_values($amounts));
        $this->assertSame(10000, array_sum($amounts));
    }

    public function test_a_child_under_six_is_not_charged_until_the_month_after_the_birthday(): void
    {
        $this->live($this->units[0]);
        $this->live($this->units[0], 'family', ['fee_exempt_until' => '2026-04-15']); // turns 6 on 15 April 2026

        $schedule = $this->schedule();
        $this->assertSame(500, $this->amounts($schedule, '2026-03')[$this->units[0]->id], 'still under 6');
        $this->assertSame(500, $this->amounts($schedule, '2026-04')[$this->units[0]->id], 'turns 6 inside April: April is still free');
        $this->assertSame(1000, $this->amounts($schedule, '2026-05')[$this->units[0]->id], 'from 1 May the child counts');
    }

    public function test_a_unit_with_only_a_small_child_still_pays_as_one(): void
    {
        $this->live($this->units[0], 'family', ['fee_exempt_until' => '2030-01-01']);

        $this->assertSame(500, $this->amounts($this->schedule())[$this->units[0]->id]);
    }

    public function test_a_business_unit_pays_three_to_five_times(): void
    {
        $this->live($this->units[0]);
        $this->inTenant($this->tenant, fn () => $this->units[0]->update(['fee_multiplier' => 3, 'fee_multiplier_note' => 'ОС от 12.03.2026, т. 5']));
        $this->inTenant($this->tenant, fn () => $this->units[1]->update(['resident_count_override' => 2, 'fee_multiplier' => 5, 'fee_multiplier_note' => 'ОС от 12.03.2026, т. 5']));

        $amounts = $this->amounts($this->schedule());

        $this->assertSame(1500, $amounts[$this->units[0]->id]);  // 1 person × 3
        $this->assertSame(5000, $amounts[$this->units[1]->id]);  // 2 people × 5
        $this->assertSame(500, $amounts[$this->units[2]->id]);
    }

    public function test_the_multiplier_is_one_three_four_or_five_and_needs_the_decision(): void
    {
        $unit = $this->units[0];
        $base = ['building_id' => $this->building->id, 'unit_type_id' => $unit->unit_type_id, 'number' => '1', 'ideal_parts' => 10];

        $this->actingAs($this->admin)->put($this->url("/units/{$unit->id}"), $base + ['fee_multiplier' => 2])->assertSessionHasErrors('fee_multiplier');
        $this->actingAs($this->admin)->put($this->url("/units/{$unit->id}"), $base + ['fee_multiplier' => 3])->assertSessionHasErrors('fee_multiplier_note');
        $this->actingAs($this->admin)->put($this->url("/units/{$unit->id}"), $base + ['fee_multiplier' => 3, 'fee_multiplier_note' => 'ОС, т. 5'])->assertRedirect();
        $this->assertSame(3, $this->inTenant($this->tenant, fn () => $unit->fresh()->fee_multiplier));

        $this->actingAs($this->admin)->put($this->url("/units/{$unit->id}"), $base + ['fee_multiplier' => ''])->assertRedirect();
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => $unit->fresh()->fee_multiplier), 'a blank multiplier is the normal rate');
    }

    public function test_the_multiplier_does_not_touch_a_total_split_by_ideal_parts_or_a_per_unit_fee(): void
    {
        $this->inTenant($this->tenant, fn () => $this->units[0]->update(['fee_multiplier' => 5, 'fee_multiplier_note' => 'ОС']));

        $perUnit = $this->amounts($this->schedule(['calc_method' => 'fixed_per_unit', 'decision_ref' => 'ОС', 'amount_minor' => 700]));

        $this->assertSame([700, 700, 700], array_values($perUnit));
    }

    public function test_a_child_can_be_marked_exempt_on_the_unit_page_and_it_is_shown(): void
    {
        $this->actingAs($this->admin)->post($this->url("/units/{$this->units[0]->id}/occupancies"), [
            'new_person' => ['name' => 'Мими'], 'kind' => 'family', 'fee_exempt_until' => '2028-09-01',
        ])->assertRedirect();

        $this->assertSame('2028-09-01', $this->inTenant($this->tenant, fn () => Occupancy::firstOrFail()->fee_exempt_until->toDateString()));
        $this->actingAs($this->admin)->get($this->url("/units/{$this->units[0]->id}"))->assertInertia(fn (Assert $p) => $p->where('occupancies.0.fee_exempt_until', '2028-09-01'));
    }

    public function test_the_per_person_rules_apply_to_management_fees_only(): void
    {
        $this->live($this->units[0]);

        $amounts = $this->amounts($this->schedule(['kind' => 'custom', 'calc_method' => 'fixed_per_resident']));

        $this->assertSame([500, 0, 0], array_values($amounts) + [0, 0, 0], 'a custom fee keeps counting only the people who live there');
    }
}
