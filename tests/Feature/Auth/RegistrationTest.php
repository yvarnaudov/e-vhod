<?php

namespace Tests\Feature\Auth;

use App\Enums\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return [
            'organization_name' => 'Домоуправление Витоша',
            'name' => 'Иван Петров',
            'email' => 'ivan@example.com',
            'password' => 'password1',
            'password_confirmation' => 'password1',
            'accept_terms' => true,
            ...$overrides,
        ];
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $this->get('/app/register')->assertOk();
    }

    public function test_registration_creates_user_tenant_default_roles_and_admin_membership(): void
    {
        $response = $this->post('/app/register', $this->payload());

        $this->assertAuthenticated();
        $response->assertRedirect(route('home', absolute: false));

        $user = User::firstWhere('email', 'ivan@example.com');
        $this->assertTrue(Str::isUuid($user->id));

        $tenant = Tenant::firstWhere('name', 'Домоуправление Витоша');
        $this->assertNotNull($tenant);
        $this->assertTrue(Str::isUuid($tenant->id));
        $this->assertSame('domoupravlenie-vitosha', $tenant->slug);
        $this->assertSame('EUR', $tenant->currency);

        app(CurrentTenant::class)->run($tenant, function () use ($user, $tenant) {
            $this->assertSame(6, Role::count());
            $this->assertTrue($user->belongsToTenant($tenant));
            $this->assertTrue($user->hasPermission(Permission::BuildingsManage));
        });
    }

    public function test_the_privacy_notice_must_be_acknowledged_and_is_recorded(): void
    {
        $this->post('/app/register', $this->payload(['accept_terms' => false]))->assertSessionHasErrors('accept_terms');
        $this->post('/app/register', array_diff_key($this->payload(), ['accept_terms' => 1]))->assertSessionHasErrors('accept_terms');
        $this->assertSame(0, User::count());

        $this->post('/app/register', $this->payload())->assertSessionHasNoErrors();
        $user = User::firstWhere('email', 'ivan@example.com');
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertSame(User::TERMS_VERSION, $user->terms_version);
    }

    public function test_custom_slug_must_be_valid_unique_and_not_reserved(): void
    {
        $this->post('/app/register', $this->payload(['slug' => 'admin']))->assertSessionHasErrors('slug');
        $this->post('/app/register', $this->payload(['slug' => 'Bad Slug']))->assertSessionHasErrors('slug');

        $this->post('/app/register', $this->payload(['slug' => 'my-org']))->assertSessionHasNoErrors();
        auth()->logout();

        $this->post('/app/register', $this->payload(['email' => 'other@example.com', 'slug' => 'my-org']))
            ->assertSessionHasErrors('slug');
    }

    public function test_slug_is_generated_uniquely_when_omitted(): void
    {
        $this->post('/app/register', $this->payload());
        auth()->logout();
        $this->post('/app/register', $this->payload(['email' => 'two@example.com']));

        $this->assertEqualsCanonicalizing(
            ['domoupravlenie-vitosha', 'domoupravlenie-vitosha-2'],
            Tenant::pluck('slug')->all(),
        );
    }

    public function test_duplicate_email_is_rejected(): void
    {
        User::factory()->create(['email' => 'ivan@example.com']);

        $this->post('/app/register', $this->payload())->assertSessionHasErrors('email');
    }
}
