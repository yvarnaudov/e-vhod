<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Narrows a building-owned model to the buildings the member may work in. See BuildingAccess. */
class BuildingScope implements Scope
{
    public function __construct(private string $column = 'building_id', private bool $orNull = false) {}

    public function apply(Builder $builder, Model $model): void
    {
        $access = app(BuildingAccess::class);

        if (! $access->narrows()) {
            return;
        }

        $column = $model->qualifyColumn($this->column);
        $ids = $access->scopeIds();

        $builder->where(fn (Builder $q) => $q->whereIn($column, $ids)->when($this->orNull, fn ($q) => $q->orWhereNull($column)));
    }
}
