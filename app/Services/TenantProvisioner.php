<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Enums\SystemRole;
use App\Models\ExpenseCategory;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\UnitType;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TenantProvisioner
{
    public function __construct(private CurrentTenant $current) {}

    /**
     * Create a tenant with its default roles and make $owner its administrator.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $owner, string $name, ?string $slug = null, array $attributes = []): Tenant
    {
        return DB::transaction(function () use ($owner, $name, $slug, $attributes) {
            $tenant = Tenant::create([
                ...$attributes,
                'name' => $name,
                'slug' => $slug ?: $this->uniqueSlug($name),
                'plan_id' => Plan::free()->getKey(),
            ]);

            $this->current->run($tenant, function () use ($owner) {
                $roles = $this->createDefaultRoles();
                $this->createDefaultUnitTypes();
                $this->createDefaultExpenseCategories();

                TenantMembership::create([
                    'user_id' => $owner->getKey(),
                    'role_id' => $roles[SystemRole::Admin->value]->getKey(),
                    'status' => MembershipStatus::Active,
                ]);
            });

            $owner->forceFill(['last_tenant_id' => $tenant->getKey()])->save();

            return $tenant;
        });
    }

    /**
     * Must run inside a tenant context.
     *
     * @return array<string, Role>
     */
    public function createDefaultRoles(): array
    {
        $roles = [];

        foreach (SystemRole::cases() as $systemRole) {
            $role = Role::create([
                'key' => $systemRole->value,
                'name' => $systemRole->label(),
                'description' => $systemRole->description(),
                'is_system' => true,
            ]);

            foreach ($systemRole->permissions() as $permission) {
                $role->permissions()->create(['permission' => $permission->value]);
            }

            $roles[$systemRole->value] = $role;
        }

        return $roles;
    }

    /** Must run inside a tenant context. */
    public function createDefaultUnitTypes(): void
    {
        foreach (UnitType::DEFAULTS as $code) {
            UnitType::create(['code' => $code, 'name' => __('unit_types.'.$code)]);
        }
    }

    /** Must run inside a tenant context. */
    public function createDefaultExpenseCategories(): void
    {
        foreach (ExpenseCategory::DEFAULTS as $key) {
            ExpenseCategory::create(['name' => __('expense_categories.'.$key)]);
        }
    }

    public function uniqueSlug(string $name): string
    {
        $base = Str::slug($name, '-', 'bg') ?: 'org';
        $base = Str::limit($base, 40, '');
        $slug = $base;
        $i = 2;

        while ($this->slugTaken($slug)) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    public function slugTaken(string $slug): bool
    {
        return in_array($slug, Tenant::RESERVED_SLUGS, true)
            || Tenant::withTrashed()->where('slug', $slug)->exists();
    }
}
