<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class PermissionsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private array $payload = ['name' => 'Блок 1', 'address' => 'ул. Витоша 1'];

    public function test_admin_can_create_update_and_delete_a_building(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());

        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/buildings", $this->payload)
            ->assertRedirect()->assertSessionHas('success');

        $building = $this->inTenant($tenant, fn () => Building::firstOrFail());
        $this->assertTrue(Str::isUuid($building->id));

        $this->actingAs($admin)->put("/app/t/{$tenant->slug}/buildings/{$building->id}", [...$this->payload, 'name' => 'Блок 2'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Блок 2', $building->fresh()->name);

        $this->actingAs($admin)->delete("/app/t/{$tenant->slug}/buildings/{$building->id}")->assertRedirect();
        $this->assertSoftDeleted('buildings', ['id' => $building->id]);
    }

    public function test_cashier_can_view_but_not_manage_buildings(): void
    {
        $tenant = $this->createTenant();
        $cashier = $this->addMember($tenant, SystemRole::Cashier);

        $building = $this->inTenant($tenant, fn () => Building::factory()->create());

        $this->actingAs($cashier)->get("/app/t/{$tenant->slug}/buildings/{$building->id}/details")->assertOk();
        $this->actingAs($cashier)->put("/app/t/{$tenant->slug}/buildings/{$building->id}", $this->payload)->assertForbidden();
        $this->actingAs($cashier)->post("/app/t/{$tenant->slug}/buildings", $this->payload)->assertForbidden();
    }

    public function test_portal_roles_have_no_back_office_access(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->addMember($tenant, SystemRole::Owner);

        $building = $this->inTenant($tenant, fn () => Building::factory()->create());

        $this->actingAs($owner)->get("/app/t/{$tenant->slug}")->assertOk();
        $this->actingAs($owner)->get("/app/t/{$tenant->slug}/buildings/{$building->id}/details")->assertForbidden();
    }

    public function test_permissions_do_not_carry_over_between_tenants(): void
    {
        $user = User::factory()->create();
        $a = $this->createTenant($user);                 // admin in A
        $b = $this->createTenant();
        $this->addMember($b, SystemRole::Owner, $user);  // owner (no rights) in B

        $this->actingAs($user)->post("/app/t/{$a->slug}/buildings", $this->payload)->assertRedirect();
        $this->actingAs($user)->post("/app/t/{$b->slug}/buildings", $this->payload)->assertForbidden();
    }

    public function test_validation_errors_are_returned_in_bulgarian(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());

        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/buildings", [])
            ->assertSessionHasErrors(['name', 'address']);

        $this->assertStringContainsString('задължително', session('errors')->first('name'));
    }

    public function test_home_redirects_to_the_users_tenant(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());

        $this->actingAs($admin)->get('/app')->assertRedirect("/app/t/{$tenant->slug}");
    }

    public function test_home_shows_switcher_when_no_last_tenant_and_multiple_memberships(): void
    {
        $user = User::factory()->create();
        $this->createTenant($user);
        $b = $this->createTenant();
        $this->addMember($b, SystemRole::Manager, $user);
        $user->forceFill(['last_tenant_id' => null])->save();

        $this->actingAs($user)->get('/app')->assertRedirect('/app/tenants');
        $this->actingAs($user)->get('/app/tenants')->assertOk();
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $tenant = $this->createTenant();

        $this->get("/app/t/{$tenant->slug}")->assertRedirect('/app/login');
    }
}
