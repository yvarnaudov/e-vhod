<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Per-tenant exception to its plan. Managed by platform admins, so deliberately not tenant-scoped. */
class TenantEntitlementOverride extends Model
{
    use HasUuids;

    /** Has a tenant_id column but is platform-managed: opts out of BelongsToTenant (checked by TenantIsolationTest). */
    public const TENANT_UNSCOPED = true;

    protected $fillable = ['tenant_id', 'key', 'value', 'reason'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
