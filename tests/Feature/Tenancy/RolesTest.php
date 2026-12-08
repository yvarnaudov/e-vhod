<?php

namespace Tests\Feature\Tenancy;

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class RolesTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_admin_can_create_edit_and_delete_a_custom_role(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());

        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/roles", [
            'name' => 'Счетоводител',
            'permissions' => [Permission::ReportsView->value, Permission::PaymentsView->value],
        ])->assertRedirect("/app/t/{$tenant->slug}/roles");

        $role = $this->inTenant($tenant, fn () => Role::with('permissions')->where('name', 'Счетоводител')->firstOrFail());
        $this->assertFalse($role->is_system);
        $this->assertCount(2, $role->permissions);
        $idBefore = $role->permissions->firstWhere('permission', 'reports.view')->id;

        $this->actingAs($admin)->put("/app/t/{$tenant->slug}/roles/{$role->id}", [
            'name' => 'Счетоводител 2',
            'permissions' => [Permission::ReportsView->value, Permission::FundsView->value],
        ])->assertSessionHasNoErrors();

        $role->load('permissions');
        $this->assertEqualsCanonicalizing(['reports.view', 'funds.view'], $role->permissions->pluck('permission')->all());
        $this->assertSame($idBefore, $role->permissions->firstWhere('permission', 'reports.view')->id, 'unchanged permissions keep their ids');

        $this->actingAs($admin)->delete("/app/t/{$tenant->slug}/roles/{$role->id}")->assertRedirect("/app/t/{$tenant->slug}/roles");
        $this->assertModelMissing($role);
    }

    public function test_role_names_are_unique_per_tenant_only(): void
    {
        $a = $this->createTenant($adminA = User::factory()->create());
        $b = $this->createTenant($adminB = User::factory()->create());

        $this->actingAs($adminA)->post("/app/t/{$a->slug}/roles", ['name' => 'Счетоводител'])->assertSessionHasNoErrors();
        $this->actingAs($adminA)->post("/app/t/{$a->slug}/roles", ['name' => 'Счетоводител'])->assertSessionHasErrors('name');
        $this->actingAs($adminB)->post("/app/t/{$b->slug}/roles", ['name' => 'Счетоводител'])->assertSessionHasNoErrors();
    }

    public function test_unknown_permissions_are_rejected(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());

        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/roles", ['name' => 'X', 'permissions' => ['do.anything']])
            ->assertSessionHasErrors('permissions.0');
    }

    public function test_admin_role_is_locked_and_system_roles_cannot_be_deleted(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $adminRole = $this->inTenant($tenant, fn () => Role::where('key', 'admin')->firstOrFail());
        $cashier = $this->inTenant($tenant, fn () => Role::where('key', 'cashier')->firstOrFail());

        $this->actingAs($admin)->put("/app/t/{$tenant->slug}/roles/{$adminRole->id}", ['name' => 'x', 'permissions' => []])->assertForbidden();
        $this->actingAs($admin)->delete("/app/t/{$tenant->slug}/roles/{$cashier->id}")->assertForbidden();
    }

    public function test_role_in_use_cannot_be_deleted(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/roles", ['name' => 'Помощник', 'permissions' => []]);
        $role = $this->inTenant($tenant, fn () => Role::where('name', 'Помощник')->firstOrFail());
        $member = User::factory()->create();
        $this->inTenant($tenant, fn () => TenantMembership::create(['user_id' => $member->id, 'role_id' => $role->id, 'status' => 'active']));

        $this->actingAs($admin)->delete("/app/t/{$tenant->slug}/roles/{$role->id}")->assertSessionHas('error');
        $this->assertModelExists($role);
    }

    public function test_cannot_edit_roles_of_another_tenant_or_without_permission(): void
    {
        $a = $this->createTenant($adminA = User::factory()->create());
        $b = $this->createTenant();
        $foreign = $this->inTenant($b, fn () => Role::where('key', 'cashier')->firstOrFail());
        $cashierUser = $this->addMember($a, SystemRole::Cashier);

        $this->actingAs($adminA)->get("/app/t/{$a->slug}/roles/{$foreign->id}/edit")->assertNotFound();
        $this->actingAs($cashierUser)->get("/app/t/{$a->slug}/roles")->assertForbidden();
    }
}
