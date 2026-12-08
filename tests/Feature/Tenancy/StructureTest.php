<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Entrance;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\SavesBuildings;
use Tests\TestCase;

class StructureTest extends TestCase
{
    use CreatesTenants, RefreshDatabase, SavesBuildings;

    private $tenant;

    private $admin;

    private Building $building;

    private string $typeId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->building = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $this->typeId = $this->inTenant($this->tenant, fn () => UnitType::where('code', 'apartment')->value('id'));
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function unitPayload(array $overrides = []): array
    {
        return [
            'building_id' => $this->building->id,
            'unit_type_id' => $this->typeId,
            'number' => '12',
            'floor' => 3,
            'area' => 65.5,
            'ideal_parts' => 2.345678,
            ...$overrides,
        ];
    }

    public function test_new_tenants_get_default_unit_types(): void
    {
        $this->assertSame(
            count(UnitType::DEFAULTS),
            $this->inTenant($this->tenant, fn () => UnitType::count()),
        );
        $this->assertSame('Апартамент', $this->inTenant($this->tenant, fn () => UnitType::where('code', 'apartment')->value('name')));
    }

    public function test_admin_can_create_update_and_delete_a_unit(): void
    {
        $this->actingAs($this->admin)->post($this->url('/units'), $this->unitPayload())->assertSessionHasNoErrors();

        $unit = $this->inTenant($this->tenant, fn () => Unit::firstOrFail());
        $this->assertTrue(Str::isUuid($unit->id));
        $this->assertSame('2.345678', $unit->ideal_parts);

        $this->actingAs($this->admin)->put($this->url("/units/{$unit->id}"), $this->unitPayload(['number' => '13']))->assertSessionHasNoErrors();
        $this->assertSame('13', $unit->fresh()->number);

        $this->actingAs($this->admin)->delete($this->url("/units/{$unit->id}"))->assertRedirect($this->url('/units'));
        $this->assertSoftDeleted('units', ['id' => $unit->id]);
    }

    public function test_duplicate_unit_numbers_are_rejected_per_building_entrance_and_type(): void
    {
        $entrance = $this->inTenant($this->tenant, fn () => Entrance::factory()->create(['building_id' => $this->building->id, 'name' => 'А']));

        $this->actingAs($this->admin)->post($this->url('/units'), $this->unitPayload(['entrance_id' => $entrance->id]))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url('/units'), $this->unitPayload(['entrance_id' => $entrance->id]))->assertSessionHasErrors('number');

        // Same number in a different entrance (or without one) is fine.
        $this->actingAs($this->admin)->post($this->url('/units'), $this->unitPayload())->assertSessionHasNoErrors();
    }

    public function test_entrance_must_belong_to_the_selected_building(): void
    {
        $other = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $foreignEntrance = $this->inTenant($this->tenant, fn () => Entrance::factory()->create(['building_id' => $other->id, 'name' => 'Б']));

        $this->actingAs($this->admin)->post($this->url('/units'), $this->unitPayload(['entrance_id' => $foreignEntrance->id]))
            ->assertSessionHasErrors('entrance_id');
    }

    public function test_references_to_other_tenants_data_are_rejected(): void
    {
        $other = $this->createTenant();
        $foreignBuilding = $this->inTenant($other, fn () => Building::factory()->create());
        $foreignType = $this->inTenant($other, fn () => UnitType::first());

        $this->actingAs($this->admin)->post($this->url('/units'), $this->unitPayload(['building_id' => $foreignBuilding->id]))
            ->assertSessionHasErrors('building_id');
        $this->actingAs($this->admin)->post($this->url('/units'), $this->unitPayload(['unit_type_id' => $foreignType->id]))
            ->assertSessionHasErrors('unit_type_id');
    }

    public function test_foreign_units_persons_and_ownerships_return_404(): void
    {
        $other = $this->createTenant();
        $unit = $this->inTenant($other, fn () => Unit::factory()->create(['unit_type_id' => UnitType::first()->id]));
        $person = $this->inTenant($other, fn () => Person::factory()->create());

        $this->actingAs($this->admin)->get($this->url("/units/{$unit->id}"))->assertNotFound();
        $this->actingAs($this->admin)->get($this->url("/persons/{$person->id}/edit"))->assertNotFound();
        $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/ownerships"), [
            'new_person' => ['name' => 'X'], 'share_numerator' => 1, 'share_denominator' => 1,
        ])->assertNotFound();

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Person::count()));
    }

    public function test_a_member_without_a_person_can_be_made_an_owner_and_gets_the_person_made_from_the_account(): void
    {
        $unit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'unit_type_id' => $this->typeId]));
        $member = $this->addMember($this->tenant, SystemRole::Manager, User::factory()->create(['name' => 'Иван Петров', 'email' => 'ivan@example.com']));

        // offered next to the persons — the manager and the administrator have none yet
        $this->actingAs($this->admin)->get($this->url("/units/{$unit->id}"))
            ->assertInertia(fn (Assert $p) => $p->where('members', fn ($m) => collect($m)->pluck('email')->contains('ivan@example.com')));

        $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/ownerships"), [
            'user_id' => $member->id, 'share_numerator' => 1, 'share_denominator' => 1,
        ])->assertSessionHasNoErrors();

        $person = $this->inTenant($this->tenant, fn () => Person::where('user_id', $member->id)->first());
        $this->assertSame('Иван Петров', $person->name);
        $this->assertSame('ivan@example.com', $person->email);
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Ownership::where('person_id', $person->id)->count()));

        // a second use of the same member reuses the person; they are no longer offered
        $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/occupancies"), ['user_id' => $member->id, 'kind' => 'owner_resident'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Person::where('user_id', $member->id)->count()));
        $this->actingAs($this->admin)->get($this->url("/units/{$unit->id}"))
            ->assertInertia(fn (Assert $p) => $p->where('members', fn ($m) => ! collect($m)->pluck('email')->contains('ivan@example.com')));
    }

    public function test_a_user_of_another_organization_cannot_be_made_a_person_here(): void
    {
        $unit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'unit_type_id' => $this->typeId]));
        $other = $this->createTenant();
        $stranger = $this->addMember($other, SystemRole::Manager);

        $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/ownerships"), [
            'user_id' => $stranger->id, 'share_numerator' => 1, 'share_denominator' => 1,
        ])->assertSessionHasErrors('user_id');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Person::count()));
    }

    public function test_a_member_gets_a_person_from_the_members_page_and_an_existing_one_with_the_same_email_is_linked(): void
    {
        $existing = $this->inTenant($this->tenant, fn () => Person::factory()->create(['name' => 'Мария', 'email' => 'maria@example.com']));
        $member = $this->addMember($this->tenant, SystemRole::Cashier, User::factory()->create(['name' => 'Мария К.', 'email' => 'maria@example.com']));
        $membership = $this->inTenant($this->tenant, fn () => TenantMembership::where('user_id', $member->id)->first());

        $this->actingAs($this->admin)->post($this->url("/members/{$membership->id}/person"))->assertSessionHasNoErrors();

        $this->assertSame($member->id, $this->inTenant($this->tenant, fn () => $existing->fresh()->user_id));
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Person::count()));
    }

    public function test_owner_can_be_added_with_an_existing_or_new_person_and_shares_are_checked(): void
    {
        $unit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'unit_type_id' => $this->typeId]));
        $existing = $this->inTenant($this->tenant, fn () => Person::factory()->create(['name' => 'Петър']));

        $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/ownerships"), [
            'person_id' => $existing->id, 'share_numerator' => 1, 'share_denominator' => 2, 'is_primary_contact' => true,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url("/units/{$unit->id}"))
            ->assertInertia(fn (Assert $p) => $p->where('shares_ok', false)->has('ownerships', 1));

        $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/ownerships"), [
            'new_person' => ['name' => 'Мария', 'email' => 'maria@example.com'],
            'share_numerator' => 1, 'share_denominator' => 2, 'is_primary_contact' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, $this->inTenant($this->tenant, fn () => Ownership::count()));
        $this->assertSame('Мария', $this->inTenant($this->tenant, fn () => Person::where('email', 'maria@example.com')->value('name')));
        // Only one primary contact at a time.
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Ownership::where('is_primary_contact', true)->count()));

        $this->actingAs($this->admin)->get($this->url("/units/{$unit->id}"))
            ->assertInertia(fn (Assert $p) => $p->where('shares_ok', true));
    }

    public function test_invalid_share_and_missing_person_are_rejected(): void
    {
        $unit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'unit_type_id' => $this->typeId]));

        $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/ownerships"), [
            'new_person' => ['name' => 'X'], 'share_numerator' => 3, 'share_denominator' => 2,
        ])->assertSessionHasErrors('share_denominator');

        $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/ownerships"), [
            'share_numerator' => 1, 'share_denominator' => 1,
        ])->assertSessionHasErrors('person_id');
    }

    public function test_residents_drive_the_resident_count_unless_overridden(): void
    {
        $unit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'unit_type_id' => $this->typeId]));

        foreach (['Иван', 'Анна'] as $name) {
            $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/occupancies"), [
                'new_person' => ['name' => $name], 'kind' => 'family',
            ])->assertSessionHasNoErrors();
        }

        // A past resident does not count.
        $past = $this->inTenant($this->tenant, fn () => Person::factory()->create());
        $this->actingAs($this->admin)->post($this->url("/units/{$unit->id}/occupancies"), [
            'person_id' => $past->id, 'kind' => 'tenant', 'valid_from' => '2020-01-01', 'valid_to' => '2021-01-01',
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, $this->inTenant($this->tenant, fn () => Unit::find($unit->id)->residentCount()));

        $this->inTenant($this->tenant, fn () => Unit::find($unit->id)->update(['resident_count_override' => 5]));
        $this->assertSame(5, $this->inTenant($this->tenant, fn () => Unit::find($unit->id)->residentCount()));
    }

    public function test_entrances_crud_and_deleting_one_keeps_its_units(): void
    {
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['entrances' => [['name' => 'А', 'floors_count' => 5, 'has_elevator' => true]]])
            ->assertSessionHasNoErrors();
        $entrance = $this->inTenant($this->tenant, fn () => Entrance::firstOrFail());
        $this->assertSame(5, $entrance->floors_count);

        // two entrances of one building may not share a name; nothing of a save with an error is written
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['entrances' => [...$this->entranceRows($this->tenant, $this->building), ['name' => 'а']]])
            ->assertSessionHasErrors('entrances.1.name');
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['name' => '', 'entrances' => [['id' => $entrance->id, 'name' => 'Б']]])
            ->assertSessionHasErrors('name');
        $this->assertSame('А', $entrance->fresh()->name);

        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['entrances' => [['id' => $entrance->id, 'name' => 'Б', 'has_elevator' => false]]])
            ->assertSessionHasNoErrors();
        $this->assertSame('Б', $entrance->fresh()->name);
        $this->assertFalse($entrance->fresh()->has_elevator);

        $unit = $this->inTenant($this->tenant, fn () => Unit::factory()->create([
            'building_id' => $this->building->id, 'entrance_id' => $entrance->id, 'unit_type_id' => $this->typeId,
        ]));

        // a row someone else added while the modal was open is neither in the list nor removed: it stays
        $theirs = $this->inTenant($this->tenant, fn () => $this->building->entrances()->create(['name' => 'В']));
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['entrances' => [['id' => $entrance->id, 'name' => 'в']]])
            ->assertSessionHasErrors('entrances.0.name'); // and its name counts
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['entrances' => []])->assertSessionHasNoErrors();
        $this->assertModelExists($entrance);

        // a row taken away is removed; its units stay, without an entrance
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['entrances' => [], 'removed' => ['entrances' => [$entrance->id]]])->assertSessionHasNoErrors();
        $this->assertModelExists($theirs);

        $this->assertModelMissing($entrance);
        $this->assertNull($this->inTenant($this->tenant, fn () => Unit::find($unit->id)->entrance_id));
    }

    public function test_a_save_without_a_tab_leaves_that_tab_alone(): void
    {
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['entrances' => [['name' => 'А']]])->assertSessionHasNoErrors();
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['name' => 'Нов блок'])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Entrance::count()));
        $this->assertSame('Нов блок', $this->building->fresh()->name);
    }

    public function test_an_entrance_of_another_building_cannot_be_changed_through_this_one(): void
    {
        $other = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $theirs = $this->inTenant($this->tenant, fn () => $other->entrances()->create(['name' => 'Чужд']));

        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['entrances' => [['id' => $theirs->id, 'name' => 'Мой']]])->assertSessionHasErrors('entrances.0.id');
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['entrances' => [], 'removed' => ['entrances' => [$theirs->id]]])->assertSessionHasErrors('removed.entrances');
        $this->assertSame('Чужд', $theirs->fresh()->name);
    }

    public function test_dashboard_reports_what_the_ideal_parts_add_up_to(): void
    {
        $this->inTenant($this->tenant, fn () => Unit::factory()->count(2)->create([
            'building_id' => $this->building->id, 'unit_type_id' => $this->typeId, 'ideal_parts' => 30,
        ]));

        config(['buildings.require_active' => true]);

        $this->actingAs($this->admin)->get($this->url())
            ->assertInertia(fn (Assert $p) => $p
                ->component('Tenant/Dashboard')
                ->where('structure.units', 2)
                ->where('structure.ideal_parts_total', 60));
    }

    public function test_person_crud_and_search(): void
    {
        $this->actingAs($this->admin)->post($this->url('/persons'), ['name' => 'Георги Георгиев', 'email' => 'g@example.com'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url('/persons'), ['name' => 'Мария Петрова'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url('/persons'), ['name' => 'X', 'email' => 'not-an-email'])->assertSessionHasErrors('email');

        $this->actingAs($this->admin)->get($this->url('/persons?q=Георги'))
            ->assertInertia(fn (Assert $p) => $p->has('persons.data', 1)->where('persons.data.0.name', 'Георги Георгиев'));
    }

    public function test_cashier_can_view_but_not_change_structure(): void
    {
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $unit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'unit_type_id' => $this->typeId]));

        $this->actingAs($cashier)->get($this->url('/units'))->assertOk();
        $this->actingAs($cashier)->get($this->url("/units/{$unit->id}"))->assertOk();
        $this->actingAs($cashier)->post($this->url('/units'), $this->unitPayload())->assertForbidden();
        $this->actingAs($cashier)->delete($this->url("/units/{$unit->id}"))->assertForbidden();
        $this->actingAs($cashier)->post($this->url('/persons'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($cashier)->post($this->url("/units/{$unit->id}/occupancies"), ['new_person' => ['name' => 'X'], 'kind' => 'other'])->assertForbidden();
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Occupancy::count()));
    }
}
