<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $current = app(CurrentTenant::class);

        if ($current->isBypassed()) {
            return;
        }

        $id = $current->id();

        if ($id === null) {
            throw TenantNotSetException::forModel($model::class);
        }

        $builder->where($model->qualifyColumn('tenant_id'), $id);
    }
}
