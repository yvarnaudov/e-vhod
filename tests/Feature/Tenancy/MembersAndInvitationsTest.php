<?php

namespace Tests\Feature\Tenancy;

use App\Enums\MembershipStatus;
use App\Enums\SystemRole;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class MembersAndInvitationsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private function roleId($tenant, SystemRole $role): string
    {
        return $this->inTenant($tenant, fn () => Role::where('key', $role->value)->value('id'));
    }

    public function test_admin_can_invite_a_new_person_who_registers_through_the_link(): void
    {
        Notification::fake();
        $tenant = $this->createTenant($admin = User::factory()->create());

        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/members/invite", [
            'email' => 'Maria@Example.com',
            'role_id' => $this->roleId($tenant, SystemRole::Cashier),
        ])->assertSessionHasNoErrors();

        $captured = null;
        Notification::assertSentOnDemand(InvitationNotification::class, function ($notification, $channels, $notifiable) use (&$captured) {
            $captured = $notification;

            return $notifiable->routes['mail'] === 'maria@example.com';
        });

        $invitation = $this->inTenant($tenant, fn () => Invitation::firstOrFail());
        $this->assertSame('maria@example.com', $invitation->email);
        $this->assertSame(64, strlen($invitation->token_hash)); // sha256 hash stored, never the raw token

        // Recreate a known token to exercise the public link.
        $fresh = $this->inTenant($tenant, fn () => Invitation::issue('maria@example.com', $invitation->role, $admin));
        auth()->logout();

        $this->get("/app/invitations/{$fresh->plain_token}")->assertOk();

        $this->post("/app/invitations/{$fresh->plain_token}", [
            'name' => 'Мария Иванова',
            'password' => 'password1',
            'password_confirmation' => 'password1',
        ])->assertRedirect("/app/t/{$tenant->slug}");

        $user = User::firstWhere('email', 'maria@example.com');
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->belongsToTenant($tenant));
        $this->assertNotNull($this->inTenant($tenant, fn () => Invitation::first())->accepted_at);

        // The link cannot be reused.
        auth()->logout();
        $this->get("/app/invitations/{$fresh->plain_token}")->assertStatus(410);
    }

    public function test_existing_user_must_log_in_then_accept(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $existing = User::factory()->create(['email' => 'petar@example.com']);

        $invitation = $this->inTenant($tenant, fn () => Invitation::issue('petar@example.com', Role::where('key', 'manager')->first(), $admin));

        $this->get("/app/invitations/{$invitation->plain_token}")->assertRedirect('/app/login');

        $this->actingAs($existing)->post("/app/invitations/{$invitation->plain_token}")
            ->assertRedirect("/app/t/{$tenant->slug}");

        $this->assertTrue($existing->belongsToTenant($tenant));
    }

    public function test_someone_else_cannot_accept_an_invitation(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $invitation = $this->inTenant($tenant, fn () => Invitation::issue('petar@example.com', Role::where('key', 'manager')->first(), $admin));

        $stranger = User::factory()->create();

        $this->actingAs($stranger)->post("/app/invitations/{$invitation->plain_token}")->assertForbidden();
        $this->assertFalse($stranger->belongsToTenant($tenant));
    }

    public function test_expired_invitation_is_rejected(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $invitation = $this->inTenant($tenant, fn () => Invitation::issue('x@example.com', Role::where('key', 'manager')->first(), $admin));
        $this->inTenant($tenant, fn () => Invitation::query()->update(['expires_at' => now()->subMinute()]));

        $this->get("/app/invitations/{$invitation->plain_token}")->assertStatus(410);
        $this->post("/app/invitations/{$invitation->plain_token}", ['name' => 'a', 'password' => 'password1', 'password_confirmation' => 'password1'])->assertStatus(410);
    }

    public function test_cannot_invite_existing_member_or_use_a_role_from_another_tenant(): void
    {
        Notification::fake();
        $tenant = $this->createTenant($admin = User::factory()->create());
        $other = $this->createTenant();

        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/members/invite", [
            'email' => $admin->email, 'role_id' => $this->roleId($tenant, SystemRole::Cashier),
        ])->assertSessionHasErrors('email');

        $this->actingAs($admin)->post("/app/t/{$tenant->slug}/members/invite", [
            'email' => 'new@example.com', 'role_id' => $this->roleId($other, SystemRole::Admin),
        ])->assertSessionHasErrors('role_id');

        Notification::assertNothingSent();
    }

    public function test_only_users_with_members_manage_can_use_member_endpoints(): void
    {
        $tenant = $this->createTenant();
        $cashier = $this->addMember($tenant, SystemRole::Cashier);

        $this->actingAs($cashier)->get("/app/t/{$tenant->slug}/members")->assertForbidden();
        $this->actingAs($cashier)->post("/app/t/{$tenant->slug}/members/invite", [])->assertForbidden();
    }

    public function test_last_manager_cannot_be_demoted_disabled_or_removed(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $membership = $this->inTenant($tenant, fn () => TenantMembership::firstOrFail());
        $cashierRole = $this->roleId($tenant, SystemRole::Cashier);

        $this->actingAs($admin)->put("/app/t/{$tenant->slug}/members/{$membership->id}", ['role_id' => $cashierRole, 'status' => 'active'])
            ->assertSessionHasErrors('membership');
        $this->actingAs($admin)->put("/app/t/{$tenant->slug}/members/{$membership->id}", ['role_id' => $membership->role_id, 'status' => 'disabled'])
            ->assertSessionHasErrors('membership');
        $this->actingAs($admin)->delete("/app/t/{$tenant->slug}/members/{$membership->id}")
            ->assertSessionHasErrors('membership');

        $this->assertSame(MembershipStatus::Active, $membership->fresh()->status);
    }

    public function test_second_admin_allows_changes_and_disabled_members_lose_access(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $second = $this->addMember($tenant, SystemRole::Admin);
        $secondMembership = $this->inTenant($tenant, fn () => TenantMembership::where('user_id', $second->id)->firstOrFail());

        $this->actingAs($admin)->put("/app/t/{$tenant->slug}/members/{$secondMembership->id}", [
            'role_id' => $secondMembership->role_id, 'status' => 'disabled',
        ])->assertSessionHasNoErrors();

        $this->actingAs($second)->get("/app/t/{$tenant->slug}")->assertNotFound();
    }

    public function test_cannot_touch_a_membership_of_another_tenant(): void
    {
        $a = $this->createTenant($adminA = User::factory()->create());
        $b = $this->createTenant();
        $foreign = $this->inTenant($b, fn () => TenantMembership::firstOrFail());

        $this->actingAs($adminA)->delete("/app/t/{$a->slug}/members/{$foreign->id}")->assertNotFound();
        $this->assertModelExists($foreign);
    }
}
