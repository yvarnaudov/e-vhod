<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Assemblies\AssemblyService;
use App\Enums\AssemblyStatus;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** The whole the quorum is counted against is what the units' идеални части add up to — not a figure typed into the building. */
class IdealPartsTotalTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            foreach ([33.333333, 33.333333, 33.333334] as $i => $parts) {
                Unit::factory()->create(['building_id' => $this->building->id, 'number' => (string) ($i + 1), 'ideal_parts' => $parts]);
            }
        });
    }

    private function total(?Building $b = null): string
    {
        return $this->inTenant($this->tenant, fn () => ($b ?? $this->building)->totalIdealParts());
    }

    public function test_the_total_is_the_exact_sum_of_the_units_of_the_building_only(): void
    {
        $this->assertSame('100.000000', $this->total(), 'no drift from adding thirds');

        $other = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $other->id, 'ideal_parts' => 7.5]));
        $this->assertSame('100.000000', $this->total());
        $this->assertSame('7.500000', $this->total($other));
    }

    public function test_a_new_a_changed_and_a_deleted_unit_move_the_total(): void
    {
        $unit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'number' => '9', 'ideal_parts' => 2.5]));
        $this->assertSame('102.500000', $this->total());

        $this->inTenant($this->tenant, fn () => $unit->update(['ideal_parts' => 1.25]));
        $this->assertSame('101.250000', $this->total());

        $this->inTenant($this->tenant, fn () => $unit->delete());
        $this->assertSame('100.000000', $this->total());
    }

    public function test_a_building_without_units_has_nothing_to_count_against(): void
    {
        $empty = $this->inTenant($this->tenant, fn () => Building::factory()->create());

        $this->assertSame('0.000000', $this->total($empty));
    }

    public function test_the_dashboard_and_the_assembly_page_show_that_sum(): void
    {
        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/active-building", ['building_id' => $this->building->id]);
        $this->actingAs($this->admin)->get("/app/t/{$this->tenant->slug}")->assertInertia(fn (Assert $p) => $p->where('structure.ideal_parts_total', 100)->where('structure.units', 3));

        $assembly = $this->inTenant($this->tenant, fn () => Assembly::create(['building_id' => $this->building->id, 'type' => 'regular', 'status' => 'draft', 'scheduled_at' => '2027-03-10 18:00', 'location' => 'X']));
        $this->actingAs($this->admin)->get("/app/t/{$this->tenant->slug}/assemblies/{$assembly->id}")->assertInertia(fn (Assert $p) => $p->where('assembly.total_parts', 100));
    }

    public function test_a_closed_assembly_keeps_the_total_it_was_decided_with(): void
    {
        $assembly = $this->inTenant($this->tenant, fn () => Assembly::create([
            'building_id' => $this->building->id, 'type' => 'regular', 'status' => AssemblyStatus::Held, 'scheduled_at' => '2026-03-10 18:00', 'location' => 'X',
            'quorum_required_bp' => 5100, 'majority_bp' => 5000, 'notice_days' => 7,
        ]));
        $this->assertSame('100.000000', $this->inTenant($this->tenant, fn () => $assembly->totalIdealParts()));

        $this->inTenant($this->tenant, fn () => app(AssemblyService::class)->close($assembly));
        $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'number' => '9', 'ideal_parts' => 50]));

        $assembly = $this->inTenant($this->tenant, fn () => $assembly->fresh());
        $this->assertSame('150.000000', $this->total(), 'the building has grown');
        $this->assertSame('100.000000', $this->inTenant($this->tenant, fn () => $assembly->totalIdealParts()), 'the protocol still counts against what it was closed with');
        $this->assertSame(100_000_000, $this->inTenant($this->tenant, fn () => app(AssemblyService::class)->totalMicro($assembly)));
    }

    public function test_the_building_form_no_longer_takes_the_counts_or_the_total(): void
    {
        $this->actingAs($this->admin)->put("/app/t/{$this->tenant->slug}/buildings/{$this->building->id}", [
            'name' => 'Нов', 'address' => 'ул. Нова 1', 'floors_count' => 9, 'entrances_count' => 9, 'total_ideal_parts' => 5,
        ])->assertSessionHasNoErrors();

        $this->assertSame('100.000000', $this->total());
        $this->assertFalse(\Schema::hasColumn('buildings', 'total_ideal_parts'));
        $this->assertFalse(\Schema::hasColumn('buildings', 'floors_count'));
        $this->assertFalse(\Schema::hasColumn('buildings', 'entrances_count'));
    }
}
