<?php

namespace Tests\Feature\Tenancy;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Models\TenantEntitlementOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** EVERYTHING_FREE (config plans.everything_free, on by default): every organization gets every feature with no limits. */
class EverythingFreeTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_every_feature_is_on_and_every_limit_is_off_whatever_the_plan(): void
    {
        config(['plans.everything_free' => true]);
        $tenant = $this->createTenant();
        $this->assertSame('free', $tenant->fresh()->plan->code);

        // Even an override that would switch something off is ignored.
        TenantEntitlementOverride::create(['tenant_id' => $tenant->id, 'key' => Entitlement::PORTAL, 'value' => false]);

        $e = Entitlements::for($tenant->fresh());

        foreach (Entitlement::features() as $feature) {
            $this->assertTrue($e->allows($feature), $feature);
        }
        foreach (Entitlement::limits() as $limit) {
            $this->assertNull($e->limit($limit), $limit);
        }
        $this->assertTrue($e->canAdd(Entitlement::MAX_BUILDINGS, 500));
    }

    public function test_switched_off_the_plans_apply_again(): void
    {
        config(['plans.everything_free' => false]);
        $tenant = $this->createTenant();

        $e = Entitlements::for($tenant->fresh());

        $this->assertSame(1, $e->limit(Entitlement::MAX_BUILDINGS));
        $this->assertFalse($e->allows(Entitlement::PORTAL));
    }
}
