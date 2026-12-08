<?php

namespace Tests\Feature\Tenancy;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Enums\MembershipStatus;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Invitation;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\PlatformAuditLog;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class EntitlementsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function usePlan(string $code): void
    {
        $this->tenant->update(['plan_id' => Plan::where('code', $code)->value('id')]);
    }

    private function override(string $key, mixed $value): void
    {
        TenantEntitlementOverride::updateOrCreate(['tenant_id' => $this->tenant->id, 'key' => $key], ['value' => $value]);
    }

    private function roleId(SystemRole $role): string
    {
        return $this->inTenant($this->tenant, fn () => Role::where('key', $role->value)->value('id'));
    }

    private function invite(string $email, SystemRole $role)
    {
        return $this->actingAs($this->admin)->post($this->url('/members/invite'), ['email' => $email, 'role_id' => $this->roleId($role)]);
    }

    private function building(): array
    {
        return ['name' => 'Блок', 'address' => 'ул. Тест 1'];
    }

    public function test_new_tenants_start_on_the_free_plan_with_the_agreed_limits(): void
    {
        $e = Entitlements::for($this->tenant->fresh());

        $this->assertSame('free', $this->tenant->fresh()->plan->code);
        $this->assertSame(1, $e->limit(Entitlement::MAX_BUILDINGS));
        $this->assertSame(0, $e->limit(Entitlement::MAX_PORTAL_USERS));
        $this->assertFalse($e->allows(Entitlement::PORTAL));
        $this->assertFalse($e->allows(Entitlement::REPORTS_PDF));
        $this->assertTrue($e->allows(Entitlement::CSV_IMPORT));
        $this->assertTrue($e->allows(Entitlement::ASSEMBLIES));
    }

    public function test_free_plan_allows_only_one_building(): void
    {
        $this->actingAs($this->admin)->post($this->url('/buildings'), $this->building())->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post($this->url('/buildings'), $this->building())
            ->assertRedirect()->assertSessionHas('error');

        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Building::count()));

        $this->actingAs($this->admin)->get($this->url())
            ->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.can.add', false)->where('buildingSwitcher.limit_message', fn ($v) => $v !== null));
    }

    public function test_deleting_a_building_frees_the_slot_and_paid_plan_is_unlimited(): void
    {
        $this->actingAs($this->admin)->post($this->url('/buildings'), $this->building());
        $building = $this->inTenant($this->tenant, fn () => Building::firstOrFail());
        $this->actingAs($this->admin)->delete($this->url("/buildings/{$building->id}"));
        $this->actingAs($this->admin)->post($this->url('/buildings'), $this->building())->assertSessionHas('success');

        $this->usePlan('paid');
        foreach (range(1, 3) as $_) {
            $this->actingAs($this->admin)->post($this->url('/buildings'), $this->building())->assertSessionHas('success');
        }
        $this->assertSame(4, $this->inTenant($this->tenant, fn () => Building::count()));
    }

    public function test_limits_are_per_tenant(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());

        $this->actingAs($this->admin)->post($this->url('/buildings'), $this->building());
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/buildings", $this->building())->assertSessionHas('success');
    }

    public function test_override_beats_the_plan_and_plan_beats_registry_default(): void
    {
        $this->override(Entitlement::MAX_BUILDINGS, 2);
        $this->override(Entitlement::REPORTS_PDF, true);
        $e = Entitlements::for($this->tenant->fresh());
        $this->assertSame(2, $e->limit(Entitlement::MAX_BUILDINGS));
        $this->assertTrue($e->allows(Entitlement::REPORTS_PDF));

        // null override = unlimited
        $this->override(Entitlement::MAX_BUILDINGS, null);
        $this->assertNull(Entitlements::for($this->tenant->fresh())->limit(Entitlement::MAX_BUILDINGS));

        // a key absent from the plan falls back to the registry default (features on, limits unlimited)
        PlanEntitlement::where('plan_id', $this->tenant->plan_id)->where('key', Entitlement::PORTAL)->delete();
        TenantEntitlementOverride::query()->delete();
        $this->assertTrue(Entitlements::for($this->tenant->fresh())->allows(Entitlement::PORTAL));
    }

    public function test_unknown_or_mismatched_keys_throw(): void
    {
        $e = Entitlements::for($this->tenant);

        $this->expectException(InvalidArgumentException::class);
        $e->allows(Entitlement::MAX_BUILDINGS); // a limit used as a feature
    }

    public function test_portal_roles_cannot_be_invited_on_the_free_plan(): void
    {
        $this->invite('owner@example.com', SystemRole::Owner)->assertSessionHasErrors('role_id');
        $this->invite('res@example.com', SystemRole::Resident)->assertSessionHasErrors('role_id');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Invitation::count()));
        Notification::assertNothingSent();

        // Staff roles are unaffected.
        $this->invite('cashier@example.com', SystemRole::Cashier)->assertSessionHasNoErrors();
        Notification::assertSentOnDemandTimes(InvitationNotification::class, 1);
    }

    public function test_portal_user_cap_counts_members_and_pending_invitations_but_not_staff(): void
    {
        $this->usePlan('paid');
        $this->override(Entitlement::MAX_PORTAL_USERS, 2);

        $this->invite('one@example.com', SystemRole::Owner)->assertSessionHasNoErrors();
        $this->invite('one@example.com', SystemRole::Owner)->assertSessionHasNoErrors(); // re-invite: still one seat
        $this->invite('two@example.com', SystemRole::Resident)->assertSessionHasNoErrors();
        $this->invite('three@example.com', SystemRole::Owner)->assertSessionHasErrors('role_id');

        // Staff do not consume portal seats.
        $this->invite('staff@example.com', SystemRole::Manager)->assertSessionHasNoErrors();
    }

    public function test_changing_a_member_to_a_portal_role_is_gated(): void
    {
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $membership = $this->inTenant($this->tenant, fn () => TenantMembership::where('user_id', $cashier->id)->firstOrFail());
        $payload = ['role_id' => $this->roleId(SystemRole::Owner), 'status' => 'active'];

        $this->actingAs($this->admin)->put($this->url("/members/{$membership->id}"), $payload)->assertSessionHasErrors('membership');

        $this->usePlan('paid');
        $this->actingAs($this->admin)->put($this->url("/members/{$membership->id}"), $payload)->assertSessionHasNoErrors();
        $this->assertSame($this->roleId(SystemRole::Owner), $membership->fresh()->role_id);
    }

    public function test_accepting_a_portal_invitation_after_a_downgrade_is_refused(): void
    {
        $this->usePlan('paid');
        $invitation = $this->inTenant($this->tenant, fn () => Invitation::issue('late@example.com', Role::where('key', 'owner')->first(), $this->admin));

        $this->usePlan('free');

        $this->post("/app/invitations/{$invitation->plain_token}", ['name' => 'Късен', 'password' => 'password1', 'password_confirmation' => 'password1'])
            ->assertForbidden();
        $this->assertNull(User::firstWhere('email', 'late@example.com'));
    }

    public function test_feature_middleware_redirects_with_an_upgrade_hint(): void
    {
        Route::middleware(['web', 'auth', 'verified', 'tenant', 'feature:'.Entitlement::REPORTS_PDF])
            ->get('/app/t/{tenant}/_pdf-probe', fn () => 'pdf')->name('probe');

        $this->actingAs($this->admin)->get($this->url('/_pdf-probe'))
            ->assertRedirect($this->url())->assertSessionHas('error');

        $this->usePlan('paid');
        $this->actingAs($this->admin)->get($this->url('/_pdf-probe'))->assertOk()->assertSee('pdf');
    }

    public function test_plan_and_entitlements_are_shared_with_the_frontend(): void
    {
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p
            ->where('plan.code', 'free')
            ->where('entitlements.max_buildings', 1)
            ->where('entitlements', fn ($e) => $e['feature.portal'] === false));
    }

    public function test_platform_admin_can_change_plan_and_manage_overrides_with_audit(): void
    {
        $super = User::factory()->create(['is_platform_admin' => true]);
        $paid = Plan::where('code', 'paid')->first();

        $this->actingAs($super)->put("/app/admin/tenants/{$this->tenant->id}/plan", ['plan_id' => $paid->id])->assertSessionHasNoErrors();
        $this->assertSame($paid->id, $this->tenant->fresh()->plan_id);

        $this->actingAs($super)->post("/app/admin/tenants/{$this->tenant->id}/overrides", [
            'key' => Entitlement::MAX_PORTAL_USERS, 'value' => '5', 'reason' => 'Договорка',
        ])->assertSessionHasNoErrors();
        $this->actingAs($super)->post("/app/admin/tenants/{$this->tenant->id}/overrides", ['key' => Entitlement::REPORTS_PDF, 'value' => '0'])->assertSessionHasNoErrors();
        $this->actingAs($super)->post("/app/admin/tenants/{$this->tenant->id}/overrides", ['key' => 'nope', 'value' => '1'])->assertSessionHasErrors('key');

        $e = Entitlements::for($this->tenant->fresh());
        $this->assertSame(5, $e->limit(Entitlement::MAX_PORTAL_USERS));
        $this->assertFalse($e->allows(Entitlement::REPORTS_PDF)); // override turns a paid feature off

        $override = TenantEntitlementOverride::where('key', Entitlement::MAX_PORTAL_USERS)->firstOrFail();
        $this->actingAs($super)->delete("/app/admin/tenants/{$this->tenant->id}/overrides/{$override->id}")->assertSessionHasNoErrors();
        $this->assertNull(Entitlements::for($this->tenant->fresh())->limit(Entitlement::MAX_PORTAL_USERS)); // back to the paid plan: unlimited

        $this->assertEqualsCanonicalizing(
            ['tenant.plan_changed', 'tenant.override_set', 'tenant.override_set', 'tenant.override_removed'],
            PlatformAuditLog::pluck('action')->all(),
        );

        $this->actingAs($super)->get("/app/admin/tenants/{$this->tenant->id}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('effective')->has('plans', 2)->where('plan_id', $paid->id));
    }

    public function test_tenant_admins_cannot_change_plans_and_overrides_stay_in_their_tenant(): void
    {
        $paid = Plan::where('code', 'paid')->first();
        $this->actingAs($this->admin)->put("/app/admin/tenants/{$this->tenant->id}/plan", ['plan_id' => $paid->id])->assertNotFound();

        $super = User::factory()->create(['is_platform_admin' => true]);
        $other = $this->createTenant();
        $foreign = TenantEntitlementOverride::create(['tenant_id' => $other->id, 'key' => Entitlement::MAX_UNITS, 'value' => 3]);

        $this->actingAs($super)->delete("/app/admin/tenants/{$this->tenant->id}/overrides/{$foreign->id}")->assertNotFound();
        $this->assertModelExists($foreign);
        $this->assertSame(MembershipStatus::Active, TenantMembership::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->first()->status);
    }
}
