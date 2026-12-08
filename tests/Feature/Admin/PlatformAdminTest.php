<?php

namespace Tests\Feature\Admin;

use App\Enums\MembershipStatus;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\PlatformAuditLog;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class PlatformAdminTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = User::factory()->create(['is_platform_admin' => true]);
    }

    public function test_only_platform_admins_can_open_the_admin_area(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());

        $this->get('/app/admin/tenants')->assertRedirect('/app/login');
        $this->actingAs($admin)->get('/app/admin/tenants')->assertNotFound();
        $this->actingAs($admin)->get("/app/admin/tenants/{$tenant->id}")->assertNotFound();
        $this->actingAs($this->super)->get('/app/admin/tenants')->assertOk();
    }

    public function test_tenant_list_shows_all_tenants_with_counts_and_supports_search(): void
    {
        $a = $this->createTenant(null, 'Алфа Домоуправление');
        $b = $this->createTenant(null, 'Бета Домоуправление');
        $this->inTenant($a, fn () => Building::factory()->count(2)->create());

        $this->actingAs($this->super)->get('/app/admin/tenants')->assertInertia(fn (Assert $p) => $p
            ->has('tenants.data', 2)
            ->where('tenants.data.0.name', 'Алфа Домоуправление')
            ->where('tenants.data.0.buildings', 2)
            ->where('tenants.data.0.members', 1)
            ->where('tenants.data.1.buildings', 0));

        $this->actingAs($this->super)->get('/app/admin/tenants?q=Бета')->assertInertia(fn (Assert $p) => $p->has('tenants.data', 1));
        $this->assertNotNull($b);
    }

    public function test_platform_admin_has_no_implicit_access_to_tenant_pages(): void
    {
        $tenant = $this->createTenant();

        $this->actingAs($this->super)->get("/app/t/{$tenant->slug}")->assertNotFound();
    }

    public function test_suspending_a_tenant_blocks_its_members_and_is_audited(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $this->actingAs($admin)->get("/app/t/{$tenant->slug}")->assertOk();

        $this->actingAs($this->super)->put("/app/admin/tenants/{$tenant->id}/status", ['status' => 'suspended'])->assertSessionHasNoErrors();

        $this->actingAs($admin)->get("/app/t/{$tenant->slug}")->assertForbidden();

        $log = PlatformAuditLog::firstOrFail();
        $this->assertSame('tenant.status_changed', $log->action);
        $this->assertEquals(['from' => 'active', 'to' => 'suspended'], $log->details); // MySQL JSON does not keep key order
        $this->assertSame($this->super->id, $log->actor_id);

        $this->actingAs($this->super)->put("/app/admin/tenants/{$tenant->id}/status", ['status' => 'bogus'])->assertSessionHasErrors('status');
        $this->actingAs($admin)->put("/app/admin/tenants/{$tenant->id}/status", ['status' => 'active'])->assertNotFound();
    }

    public function test_impersonation_switches_user_is_audited_and_can_be_stopped(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $cashier = $this->addMember($tenant, SystemRole::Cashier);

        $this->actingAs($this->super)->post("/app/admin/tenants/{$tenant->id}/impersonate/{$cashier->id}")
            ->assertRedirect("/app/t/{$tenant->slug}");

        $this->assertAuthenticatedAs($cashier);
        $this->get("/app/t/{$tenant->slug}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('impersonating', true));
        $this->get('/app/admin/tenants')->assertNotFound(); // the admin area is closed while impersonating
        $this->get("/app/t/{$tenant->slug}/members")->assertForbidden(); // the cashier's own limits apply

        $this->post('/app/impersonation/stop')->assertRedirect('/app/admin/tenants');
        $this->assertAuthenticatedAs($this->super);
        $this->post('/app/impersonation/stop')->assertNotFound();

        $this->assertSame(['impersonation.start', 'impersonation.stop'], PlatformAuditLog::orderBy('created_at')->orderBy('id')->pluck('action')->all());
        $this->assertSame($cashier->id, PlatformAuditLog::where('action', 'impersonation.start')->value('target_user_id'));
    }

    public function test_impersonation_is_limited_to_active_members_of_that_tenant(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $otherTenant = $this->createTenant($outsider = User::factory()->create());
        $disabled = $this->addMember($tenant, SystemRole::Cashier);
        $this->inTenant($tenant, fn () => TenantMembership::where('user_id', $disabled->id)->update(['status' => MembershipStatus::Disabled]));
        $otherSuper = User::factory()->create(['is_platform_admin' => true]);
        $this->addMember($tenant, SystemRole::Manager, $otherSuper);

        $this->actingAs($this->super)->post("/app/admin/tenants/{$tenant->id}/impersonate/{$outsider->id}")->assertNotFound();
        $this->actingAs($this->super)->post("/app/admin/tenants/{$tenant->id}/impersonate/{$disabled->id}")->assertNotFound();
        $this->actingAs($this->super)->post("/app/admin/tenants/{$tenant->id}/impersonate/{$otherSuper->id}")->assertForbidden();
        $this->actingAs($admin)->post("/app/admin/tenants/{$tenant->id}/impersonate/{$admin->id}")->assertNotFound();

        $this->assertSame(0, PlatformAuditLog::count());
        $this->assertNotNull($otherTenant);
    }

    public function test_make_admin_command_grants_and_revokes(): void
    {
        $user = User::factory()->create(['email' => 'boss@example.com']);

        $this->artisan('platform:make-admin', ['email' => 'BOSS@example.com'])->assertSuccessful();
        $this->assertTrue($user->fresh()->is_platform_admin);

        $this->artisan('platform:make-admin', ['email' => 'boss@example.com', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($user->fresh()->is_platform_admin);

        $this->artisan('platform:make-admin', ['email' => 'nobody@example.com'])->assertFailed();
    }
}
