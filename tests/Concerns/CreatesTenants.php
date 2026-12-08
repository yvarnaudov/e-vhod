<?php

namespace Tests\Concerns;

use App\Enums\MembershipStatus;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\TenantProvisioner;
use App\Tenancy\CurrentTenant;

trait CreatesTenants
{
    /** Creates a tenant (with default roles) whose administrator is a fresh user. */
    protected function createTenant(?User $admin = null, ?string $name = null): Tenant
    {
        $admin ??= User::factory()->create();

        return app(TenantProvisioner::class)->create($admin, $name ?? fake()->company());
    }

    /** Adds a user to the tenant with one of the default roles. */
    protected function addMember(Tenant $tenant, SystemRole $role, ?User $user = null): User
    {
        $user ??= User::factory()->create();

        app(CurrentTenant::class)->run($tenant, function () use ($role, $user) {
            TenantMembership::create([
                'user_id' => $user->getKey(),
                'role_id' => Role::where('key', $role->value)->firstOrFail()->getKey(),
                'status' => MembershipStatus::Active,
            ]);
        });

        return $user;
    }

    /** Run a callback as the given tenant (for creating fixtures). */
    protected function inTenant(Tenant $tenant, callable $callback): mixed
    {
        return app(CurrentTenant::class)->run($tenant, $callback);
    }
}
