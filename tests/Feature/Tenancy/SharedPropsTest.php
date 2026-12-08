<?php

namespace Tests\Feature\Tenancy;

use App\Enums\MembershipStatus;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class SharedPropsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    /** The front-end keeps Ziggy's `tenant` default in step with the page, because Inertia visits do not reload the @routes payload. */
    public function test_route_defaults_follow_the_current_tenant(): void
    {
        $a = $this->createTenant($admin = User::factory()->create());
        $b = $this->createTenant($admin);

        $this->actingAs($admin)->get("/app/t/{$a->slug}")
            ->assertInertia(fn (Assert $p) => $p->where('routeDefaults.tenant', $a->slug));
        $this->actingAs($admin)->get("/app/t/{$b->slug}")
            ->assertInertia(fn (Assert $p) => $p->where('routeDefaults.tenant', $b->slug));
    }

    public function test_route_defaults_are_empty_outside_a_tenant(): void
    {
        $this->createTenant($admin = User::factory()->create());

        $this->actingAs($admin)->get('/app/tenants')
            ->assertInertia(fn (Assert $p) => $p->where('routeDefaults', []));
    }

    /** The profile sits outside /t/{tenant}: the organization last worked in stays its context, so the menu is still there. */
    public function test_the_profile_keeps_the_last_organization_as_its_context(): void
    {
        $a = $this->createTenant($admin = User::factory()->create());
        $this->actingAs($admin)->get("/app/t/{$a->slug}")->assertOk();

        // a real second request starts with no tenant: the test process keeps the first one in its container, which would hide the problem
        app(CurrentTenant::class)->set(null);

        $this->actingAs($admin->fresh())->get('/app/profile')
            ->assertInertia(fn (Assert $p) => $p->where('auth.tenant.slug', $a->slug)->where('routeDefaults.tenant', $a->slug)->has('auth.can'));
    }

    public function test_the_profile_ignores_an_organization_the_user_no_longer_belongs_to(): void
    {
        $a = $this->createTenant($admin = User::factory()->create());
        $this->createTenant($other = User::factory()->create());
        $other->forceFill(['last_tenant_id' => $a->getKey()])->save();

        $this->actingAs($other)->get('/app/profile')
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('auth.tenant', null)->where('routeDefaults', []));
    }

    /** The account menu links to the list of organizations only when there is a choice: one organization has nothing to switch to. */
    public function test_the_number_of_organizations_counts_only_active_memberships(): void
    {
        $a = $this->createTenant($admin = User::factory()->create());

        $this->actingAs($admin)->get("/app/t/{$a->slug}")
            ->assertInertia(fn (Assert $p) => $p->where('auth.organizations', 1));

        $b = $this->createTenant($admin);
        $this->actingAs($admin)->get("/app/t/{$a->slug}")
            ->assertInertia(fn (Assert $p) => $p->where('auth.organizations', 2));

        $admin->memberships()->where('tenant_id', $b->getKey())->update(['status' => MembershipStatus::Disabled]);
        $this->actingAs($admin)->get("/app/t/{$a->slug}")
            ->assertInertia(fn (Assert $p) => $p->where('auth.organizations', 1));
    }

    /** The account menu names the user's role in the open organization; outside one there is none. */
    public function test_the_role_in_the_open_organization_is_shared(): void
    {
        $a = $this->createTenant($admin = User::factory()->create());
        $role = $admin->membershipFor($a)->role->name;

        $this->actingAs($admin)->get("/app/t/{$a->slug}")
            ->assertInertia(fn (Assert $p) => $p->where('auth.role', $role));

        app(CurrentTenant::class)->set(null);
        $this->actingAs($admin)->get('/app/tenants')
            ->assertInertia(fn (Assert $p) => $p->where('auth.role', null));
    }
}
