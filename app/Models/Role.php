<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\Permission;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    use Auditable, BelongsToTenant, HasFactory, HasUuids;

    protected $fillable = ['key', 'name', 'description', 'is_system'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(RolePermission::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    /** @return list<Permission> */
    public function permissionEnums(): array
    {
        return $this->permissions
            ->map(fn (RolePermission $p) => Permission::tryFrom($p->permission))
            ->filter()
            ->values()
            ->all();
    }
}
