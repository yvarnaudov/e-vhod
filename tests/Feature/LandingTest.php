<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** The public landing page lives at the root; the system itself (sign-in included) lives behind /app. */
class LandingTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_guests_see_the_landing_page_at_the_root(): void
    {
        $this->get('/')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Welcome')->where('canLogin', true)->where('canRegister', true));
    }

    public function test_members_are_sent_from_the_landing_page_into_the_app(): void
    {
        $user = User::factory()->create();
        $tenant = $this->createTenant($user);

        $this->actingAs($user)->get('/')->assertRedirect('/app');
        $this->actingAs($user)->get('/app')->assertRedirect("/app/t/{$tenant->slug}");
    }

    public function test_the_app_entry_asks_guests_to_sign_in(): void
    {
        $this->get('/app')->assertRedirect('/app/login');
        $this->get('/app/login')->assertOk();
        $this->get('/app/register')->assertOk();
    }

    public function test_the_old_addresses_are_gone(): void
    {
        $user = User::factory()->create();
        $tenant = $this->createTenant($user);

        $this->get('/login')->assertNotFound();
        $this->actingAs($user)->get("/t/{$tenant->slug}")->assertNotFound();
        $this->actingAs($user)->get('/profile')->assertNotFound();
    }
}
