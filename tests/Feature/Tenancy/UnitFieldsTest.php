<?php

namespace Tests\Feature\Tenancy;

use App\Models\Building;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** A unit is named by its kind and number: it has no name of its own and no area of common parts. */
class UnitFieldsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_a_unit_is_saved_without_a_name_and_the_list_searches_by_number(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        [$building, $type] = $this->inTenant($tenant, fn () => [Building::factory()->create(), UnitType::firstOrFail()]);

        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/units", [
            'building_id' => $building->id, 'unit_type_id' => $type->id, 'number' => '41', 'ideal_parts' => 2.5, 'area' => 64,
            'name' => 'Ъглов', 'common_parts_area' => 9, // no longer fields: ignored, not stored
        ])->assertSessionHasNoErrors();
        $this->inTenant($tenant, fn () => Unit::factory()->create(['building_id' => $building->id, 'number' => '7']));

        $unit = $this->inTenant($tenant, fn () => Unit::where('number', '41')->firstOrFail());
        $this->assertSame('2.500000', $unit->ideal_parts);
        $this->assertArrayNotHasKey('name', $unit->getAttributes());

        $this->actingAs($admin)->get("/app/t/{$tenant->slug}/units?q=41")->assertInertia(fn (Assert $p) => $p->has('units.data', 1)->where('units.data.0.number', '41')->missing('units.data.0.name')->missing('units.data.0.common_parts_area'));
        // the way back from the edit page names the unit by its kind and number
        $this->actingAs($admin)->get("/app/t/{$tenant->slug}/units/{$unit->id}/edit")->assertInertia(fn (Assert $p) => $p->where('unit.type.name', $type->name)->where('unit.number', '41'));
        $this->assertFalse(Schema::hasColumn('units', 'name'));
        $this->assertFalse(Schema::hasColumn('units', 'common_parts_area'));
    }
}
