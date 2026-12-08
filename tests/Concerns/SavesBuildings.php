<?php

namespace Tests\Concerns;

use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Entrance;
use App\Models\Tenant;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/** What the building modal sends on "Save": the building's own fields as they are, plus the tabs given (BuildingEditor). */
trait SavesBuildings
{
    /** @param  array<string, mixed>  $tabs  e.g. ['registry' => [...]], ['entrances' => [...]] */
    protected function saveBuilding(User $user, Tenant $tenant, Building $building, array $tabs): TestResponse
    {
        $basic = $this->inTenant($tenant, fn () => Building::withoutGlobalScopes()->findOrFail($building->id)->only(['name', 'address']));

        return $this->actingAs($user)->put("/app/t/{$tenant->slug}/buildings/{$building->id}", [...$basic, ...$tabs]);
    }

    /** The building's officers as the modal holds them, to send back with a change. @return list<array<string, mixed>> */
    protected function officerRows(Tenant $tenant, Building $building): array
    {
        return $this->inTenant($tenant, fn () => BuildingOfficer::where('building_id', $building->id)->get()->map(fn (BuildingOfficer $o) => [
            'id' => $o->id, 'position' => $o->position->value, 'valid_from' => $o->valid_from?->toDateString(), 'valid_to' => $o->valid_to?->toDateString(),
        ])->all());
    }

    /** @return list<array<string, mixed>> */
    protected function entranceRows(Tenant $tenant, Building $building): array
    {
        return $this->inTenant($tenant, fn () => Entrance::where('building_id', $building->id)->get()
            ->map(fn (Entrance $e) => $e->only(['id', 'name', 'floors_count', 'has_elevator']))->all());
    }

    /** The organization's kinds of unit as the modal holds them. @return list<array{id: string, name: string}> */
    protected function unitTypeRows(Tenant $tenant): array
    {
        return $this->inTenant($tenant, fn () => UnitType::orderBy('name')->get()->map(fn (UnitType $t) => $t->only(['id', 'name']))->all());
    }
}
