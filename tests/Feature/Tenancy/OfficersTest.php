<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\SavesBuildings;
use Tests\TestCase;

class OfficersTest extends TestCase
{
    use CreatesTenants, RefreshDatabase, SavesBuildings;

    public function test_officers_can_be_added_with_existing_or_new_person_changed_and_removed(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $building = $this->inTenant($tenant, fn () => Building::factory()->create());
        $person = $this->inTenant($tenant, fn () => Person::factory()->create());

        $this->saveBuilding($admin, $tenant, $building, ['officers' => [
            ['person_id' => $person->id, 'position' => 'chairman', 'valid_from' => '2026-01-01'],
            ['new_person_name' => 'Нов Контрольор', 'position' => 'controller'],
        ]])->assertSessionHasNoErrors();

        $officers = $this->inTenant($tenant, fn () => BuildingOfficer::with('person')->get());
        $this->assertCount(2, $officers);
        $this->assertContains('Нов Контрольор', $officers->pluck('person.name')->all());

        // a row keeps its person; its post and term can change
        $rows = $this->officerRows($tenant, $building);
        $rows[0]['valid_to'] = '2027-06-30';
        $this->saveBuilding($admin, $tenant, $building, ['officers' => $rows])->assertSessionHasNoErrors();
        $this->assertSame('2027-06-30', $this->inTenant($tenant, fn () => BuildingOfficer::find($rows[0]['id'])->valid_to->toDateString()));

        $this->saveBuilding($admin, $tenant, $building, ['officers' => [$rows[1]], 'removed' => ['officers' => [$rows[0]['id']]]])->assertSessionHasNoErrors();
        $this->assertSame([$rows[1]['id']], $this->inTenant($tenant, fn () => BuildingOfficer::pluck('id')->all()));
    }

    public function test_invalid_input_and_foreign_references_are_rejected(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $building = $this->inTenant($tenant, fn () => Building::factory()->create());
        $foreignPerson = $this->inTenant($other, fn () => Person::factory()->create());
        $foreignBuilding = $this->inTenant($other, fn () => Building::factory()->create());
        $foreignOfficer = $this->inTenant($other, fn () => $foreignBuilding->officers()->create(['person_id' => $foreignPerson->id, 'position' => 'chairman']));

        $save = fn (array $row, array $removed = []) => $this->saveBuilding($admin, $tenant, $building, ['officers' => [$row], 'removed' => $removed]);
        $save(['person_id' => $foreignPerson->id, 'position' => 'chairman'])->assertSessionHasErrors('officers.0.person_id');
        $save(['new_person_name' => 'X', 'position' => 'king'])->assertSessionHasErrors('officers.0.position');
        $save(['position' => 'chairman'])->assertSessionHasErrors('officers.0.person_id');
        $save(['new_person_name' => 'X', 'position' => 'chairman', 'valid_from' => '2026-05-01', 'valid_to' => '2026-01-01'])->assertSessionHasErrors('officers.0.valid_to');
        $save(['id' => $foreignOfficer->id, 'position' => 'cashier'])->assertSessionHasErrors('officers.0.id');
        $this->assertSame(0, $this->inTenant($tenant, fn () => BuildingOfficer::count()));

        $save(['new_person_name' => 'X', 'position' => 'chairman'], ['officers' => [$foreignOfficer->id]])->assertSessionHasErrors('removed.officers');
        $this->actingAs($admin)->put("/app/t/{$tenant->slug}/buildings/{$foreignBuilding->id}", ['name' => 'X', 'address' => 'X', 'officers' => [], 'removed' => ['officers' => [$foreignOfficer->id]]])
            ->assertNotFound();
        $this->assertSame(1, $this->inTenant($other, fn () => BuildingOfficer::count()));
    }

    public function test_only_building_managers_can_change_officers(): void
    {
        $tenant = $this->createTenant();
        $building = $this->inTenant($tenant, fn () => Building::factory()->create());
        $cashier = $this->addMember($tenant, SystemRole::Cashier);

        $this->saveBuilding($cashier, $tenant, $building, ['officers' => [['new_person_name' => 'X', 'position' => 'cashier']]])->assertForbidden();
        $this->actingAs($cashier)->get("/app/t/{$tenant->slug}/buildings/{$building->id}/details")->assertOk()->assertJsonPath('persons', []);
    }
}
