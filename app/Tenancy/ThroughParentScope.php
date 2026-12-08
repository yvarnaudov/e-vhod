<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** For records without a building of their own (ownerships, votes…): visible when their parent is. */
class ThroughParentScope implements Scope
{
    /** @param class-string<Model> $parent */
    public function __construct(private string $foreignKey, private string $parent) {}

    public function apply(Builder $builder, Model $model): void
    {
        if (! app(BuildingAccess::class)->narrows()) {
            return;
        }

        $builder->whereIn($model->qualifyColumn($this->foreignKey), $this->parent::query()->select('id'));
    }
}
