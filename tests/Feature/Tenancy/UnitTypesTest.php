<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\SavesBuildings;
use Tests\TestCase;

class UnitTypesTest extends TestCase
{
    use CreatesTenants, RefreshDatabase, SavesBuildings;

    public function test_types_can_be_added_renamed_and_deleted_unless_in_use(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $building = $this->inTenant($tenant, fn () => Building::factory()->create());

        // The list is fetched by the building modal's tab as a partial reload of whatever page is open.
        $this->actingAs($admin)->get("/app/t/{$tenant->slug}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->reloadOnly('unitTypes', fn (Assert $r) => $r->has('unitTypes', 10)->where('unitTypes.0.builtin', true)));

        $save = fn (array $types) => $this->saveBuilding($admin, $tenant, $building, ['unit_types' => $types]);
        $save([...$this->unitTypeRows($tenant), ['name' => 'Складове']])->assertSessionHasNoErrors();
        $save([...$this->unitTypeRows($tenant), ['name' => 'Складове']])->assertSessionHasErrors('unit_types.11.name');       // names are unique per organization
        $save([...$this->unitTypeRows($tenant), ['name' => '']])->assertSessionHasErrors('unit_types.11.name');

        [$custom, $apartment] = $this->inTenant($tenant, fn () => [UnitType::where('name', 'Складове')->firstOrFail(), UnitType::where('code', 'apartment')->firstOrFail()]);
        $this->assertNull($custom->code);

        $rename = fn (UnitType $type, string $name) => array_map(fn ($row) => $row['id'] === $type->id ? ['id' => $type->id, 'name' => $name] : $row, $this->unitTypeRows($tenant));
        $save($rename($apartment, 'Жилище'))->assertSessionHasNoErrors();
        $this->assertSame('Жилище', $apartment->fresh()->name);
        $this->assertSame('apartment', $apartment->fresh()->code, 'a rename keeps the built-in code');
        $save($rename($apartment, 'Складове'))->assertSessionHasErrors();
        $this->assertSame('Жилище', $apartment->fresh()->name);
        $save($rename($apartment, 'Жилище'))->assertSessionHasNoErrors(); // its own name is fine

        $without = fn (UnitType $type) => array_values(array_filter($this->unitTypeRows($tenant), fn ($row) => $row['id'] !== $type->id));
        $remove = fn (UnitType $type) => $this->saveBuilding($admin, $tenant, $building, ['unit_types' => $without($type), 'removed' => ['unit_types' => [$type->id]]]);

        // a type with units cannot go
        $this->inTenant($tenant, function () use ($apartment, $building) {
            Unit::factory()->create(['building_id' => $building->id, 'unit_type_id' => $apartment->id]);
        });
        $remove($apartment)->assertSessionHasErrors(['unit_types' => __('units.type_in_use')]);
        $this->assertModelExists($apartment);

        // nor one a fee schedule targets
        $this->inTenant($tenant, function () use ($custom) {
            $b = Building::factory()->create();
            FeeSchedule::create([
                'building_id' => $b->id, 'fund_id' => Fund::where('building_id', $b->id)->value('id'), 'name' => 'За складове', 'kind' => 'maintenance', 'calc_method' => 'fixed_per_unit',
                'amount_minor' => 100, 'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 10, 'applies_to' => 'unit_types', 'target_ids' => [$custom->id], 'active' => true,
            ]);
        });
        $remove($custom)->assertSessionHasErrors('unit_types');
        $this->assertModelExists($custom);

        $free = $this->inTenant($tenant, fn () => UnitType::where('code', 'attic')->firstOrFail());
        $remove($free)->assertSessionHasNoErrors();
        $this->assertModelMissing($free);
    }

    public function test_a_type_used_in_a_building_the_member_does_not_work_in_cannot_be_removed(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        [$mine, $theirs] = $this->inTenant($tenant, fn () => [Building::factory()->create(), Building::factory()->create()]);
        $garage = $this->inTenant($tenant, fn () => UnitType::where('code', 'garage')->firstOrFail());
        $this->inTenant($tenant, fn () => Unit::factory()->create(['building_id' => $theirs->id, 'unit_type_id' => $garage->id]));
        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/active-building", ['building_id' => $mine->id]);

        $rows = array_values(array_filter($this->unitTypeRows($tenant), fn ($row) => $row['id'] !== $garage->id));
        $this->saveBuilding($admin, $tenant, $mine, ['unit_types' => $rows, 'removed' => ['unit_types' => [$garage->id]]])->assertSessionHasErrors('unit_types');
        $this->assertModelExists($garage);
    }

    public function test_rights_and_isolation(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $type = $this->inTenant($tenant, fn () => UnitType::firstOrFail());

        $resident = $this->addMember($tenant, SystemRole::Resident);
        $cashier = $this->addMember($tenant, SystemRole::Cashier);   // views units, does not manage them
        $building = $this->inTenant($tenant, fn () => Building::factory()->create());
        $this->saveBuilding($resident, $tenant, $building, ['unit_types' => [['name' => 'X']]])->assertForbidden();
        $this->actingAs($cashier)->get("/app/t/{$tenant->slug}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->reloadOnly('unitTypes', fn (Assert $r) => $r->has('unitTypes', 0)));
        $this->saveBuilding($cashier, $tenant, $building, ['unit_types' => [['name' => 'X']]])->assertForbidden();

        $otherBuilding = $this->inTenant($other, fn () => Building::factory()->create());
        $this->saveBuilding($otherAdmin, $other, $otherBuilding, ['unit_types' => [...$this->unitTypeRows($other), ['id' => $type->id, 'name' => 'Hack']]])->assertSessionHasErrors();
        $this->assertNotSame('Hack', $type->fresh()->name);
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}")->assertInertia(fn (Assert $p) => $p->reloadOnly('unitTypes', fn (Assert $r) => $r->has('unitTypes', 10)));
    }
}
