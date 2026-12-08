<?php

namespace App\Tenancy;

use App\Models\BuildingOfficer;
use App\Models\Occupancy;
use App\Models\Ownership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Persons belong to the organization, not to a building. A restricted member sees the persons tied to their buildings
 * (owners, residents, officers) and those not tied to any yet (so a new person can be created, then linked) — not
 * the owners of buildings they have no access to.
 */
class PersonScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! app(BuildingAccess::class)->narrows()) {
            return;
        }

        $id = $model->qualifyColumn('id');
        $linked = fn (string $class, string $column) => $class::withoutGlobalScope(ThroughParentScope::class)->withoutGlobalScope(BuildingScope::class)->select($column);

        $builder->where(fn (Builder $q) => $q
            ->whereIn($id, Ownership::query()->select('person_id'))        // through the (scoped) unit
            ->orWhereIn($id, Occupancy::query()->select('person_id'))
            ->orWhereIn($id, BuildingOfficer::query()->select('person_id'))
            ->orWhere(fn (Builder $q) => $q->whereNotIn($id, $linked(Ownership::class, 'person_id'))
                ->whereNotIn($id, $linked(Occupancy::class, 'person_id'))
                ->whereNotIn($id, $linked(BuildingOfficer::class, 'person_id'))));
    }
}
