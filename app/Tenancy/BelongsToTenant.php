<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Put this on EVERY model whose table has a tenant_id column.
 * A CI test (TenancyCoverageTest) enforces that.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function ($model) {
            if ($model->tenant_id !== null) {
                return;
            }

            $current = app(CurrentTenant::class);

            if ($current->id() === null) {
                throw TenantNotSetException::forModel($model::class);
            }

            $model->tenant_id = $current->id();
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class)->withoutGlobalScopes();
    }
}
