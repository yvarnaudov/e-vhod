<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\Building;
use App\Models\Entrance;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\AnnouncementNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class AnnouncementsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $block;

    private Building $house;

    private Entrance $entranceA;

    private Entrance $entranceB;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->block = Building::factory()->create();
            $this->house = Building::factory()->create();
            $this->entranceA = Entrance::factory()->create(['building_id' => $this->block->id, 'name' => 'А']);
            $this->entranceB = Entrance::factory()->create(['building_id' => $this->block->id, 'name' => 'Б']);

            // owner in entrance A, owner in entrance B, a tenant (resident) in B, an owner of the house, and someone without e-mail
            $own = fn (Building $b, ?Entrance $e, ?string $email = null) => tap(Unit::factory()->create(['building_id' => $b->id, 'entrance_id' => $e?->id]), fn ($u) => Ownership::create([
                'unit_id' => $u->id, 'share_numerator' => 1, 'share_denominator' => 1, 'person_id' => Person::factory()->create(['email' => $email])->id,
            ]));
            $own($this->block, $this->entranceA, 'owner.a@example.com');
            $unitB = $own($this->block, $this->entranceB, 'owner.b@example.com');
            $own($this->house, null, 'owner.house@example.com');
            $own($this->block, $this->entranceA, null);
            Occupancy::create(['unit_id' => $unitB->id, 'person_id' => Person::factory()->create(['email' => 'tenant.b@example.com'])->id, 'kind' => 'tenant']);
            Occupancy::create(['unit_id' => $unitB->id, 'person_id' => Person::factory()->create(['email' => 'moved.out@example.com'])->id, 'kind' => 'tenant', 'valid_to' => '2020-01-01']);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function announce(array $o = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->post($this->url('/announcements'), ['title' => 'Спиране на водата', 'body' => "Утре от 9 до 12 ч.\n\nМоля, запасете вода.", ...$o]);
    }

    private function latest(): Announcement
    {
        return $this->inTenant($this->tenant, fn () => Announcement::latest('created_at')->latest('id')->firstOrFail());
    }

    private function emails(): array
    {
        $to = [];
        Notification::assertSentOnDemand(AnnouncementNotification::class, function ($n, $channels, $notifiable) use (&$to) {
            $to[] = $notifiable->routes['mail'];

            return true;
        });
        sort($to);

        return $to;
    }

    public function test_create_edit_delete_and_validation(): void
    {
        $this->announce(['building_id' => $this->block->id, 'pinned' => true])->assertRedirect();
        $a = $this->latest();
        $this->assertTrue(Str::isUuid($a->id));
        $this->assertTrue($a->pinned);
        $this->assertSame('published', $a->state());

        $this->actingAs($this->admin)->put($this->url("/announcements/{$a->id}"), ['title' => 'Ново заглавие', 'body' => 'Нов текст'])->assertSessionHasNoErrors();
        $this->assertSame(['Ново заглавие', false, null], [$a->fresh()->title, $a->fresh()->pinned, $a->fresh()->building_id]);

        $this->actingAs($this->admin)->delete($this->url("/announcements/{$a->id}"))->assertRedirect($this->url('/announcements'));
        $this->assertSoftDeleted('announcements', ['id' => $a->id]);

        $this->announce(['title' => ''])->assertSessionHasErrors('title');
        $this->announce(['body' => ''])->assertSessionHasErrors('body');
        $this->announce(['publish_at' => '2026-05-01 10:00', 'expires_at' => '2026-04-01 10:00'])->assertSessionHasErrors('expires_at');
    }

    public function test_references_must_belong_to_the_tenant_and_the_entrance_to_the_building(): void
    {
        $other = $this->createTenant();
        $foreignBuilding = $this->inTenant($other, fn () => Building::factory()->create());

        $this->announce(['building_id' => $foreignBuilding->id])->assertSessionHasErrors('building_id');
        $this->announce(['building_id' => $this->house->id, 'entrance_id' => $this->entranceA->id])->assertSessionHasErrors('entrance_id'); // entrance of another building
        $this->announce(['entrance_id' => $this->entranceA->id])->assertSessionHasErrors('entrance_id');                                   // entrance without a building
        $this->announce(['building_id' => $this->block->id, 'entrance_id' => $this->entranceA->id])->assertSessionHasNoErrors();
    }

    public function test_state_follows_the_publish_and_expiry_dates(): void
    {
        $this->announce(['publish_at' => now()->addDay()->format('Y-m-d H:i')]);
        $scheduled = $this->latest();
        $this->announce(['expires_at' => now()->subHour()->format('Y-m-d H:i'), 'publish_at' => now()->subDay()->format('Y-m-d H:i')]);
        $expired = $this->latest();

        $this->assertSame('scheduled', $scheduled->state());
        $this->assertSame('expired', $expired->state());
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Announcement::published()->whereKey([$scheduled->id, $expired->id])->count()));
    }

    public function test_an_immediate_announcement_with_email_is_sent_to_the_right_people_once(): void
    {
        $this->announce(['notify_by_email' => true, 'building_id' => $this->block->id, 'entrance_id' => $this->entranceB->id])->assertSessionHas('success');

        // Entrance B only: its owner and its CURRENT tenant; not entrance A, the house, the person who moved out, or people without e-mail.
        $this->assertSame(['owner.b@example.com', 'tenant.b@example.com'], $this->emails());
        $this->assertNotNull($this->latest()->emailed_at);
    }

    public function test_building_and_organization_wide_audiences(): void
    {
        $this->announce(['notify_by_email' => true, 'building_id' => $this->block->id]);
        $this->assertSame(['owner.a@example.com', 'owner.b@example.com', 'tenant.b@example.com'], $this->emails());

        Notification::fake();
        $this->announce(['notify_by_email' => true]);   // every building
        $this->assertSame(['owner.a@example.com', 'owner.b@example.com', 'owner.house@example.com', 'tenant.b@example.com'], $this->emails());
    }

    public function test_scheduled_announcements_are_emailed_once_by_the_command(): void
    {
        $this->announce(['notify_by_email' => true, 'publish_at' => now()->addHours(2)->format('Y-m-d H:i')]);
        $this->artisan('announcements:send-due')->assertSuccessful();
        Notification::assertNothingSent();                       // not yet due

        $this->inTenant($this->tenant, fn () => Announcement::query()->update(['publish_at' => now()->subMinute()]));
        $this->artisan('announcements:send-due')->assertSuccessful();
        $this->assertCount(4, $this->emails());
        $this->assertNotNull($this->latest()->emailed_at);

        Notification::fake();
        $this->artisan('announcements:send-due')->assertSuccessful();   // idempotent
        Notification::assertNothingSent();
    }

    public function test_emailing_is_a_plan_feature(): void
    {
        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => 'feature.email_notifications', 'value' => false]);

        $this->announce(['notify_by_email' => true])->assertSessionHasErrors('notify_by_email');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Announcement::count()));

        $this->announce()->assertSessionHasNoErrors();                                             // without e-mail it still works
        $a = $this->latest();
        $this->actingAs($this->admin)->post($this->url("/announcements/{$a->id}/send"))->assertSessionHasErrors('entitlement');
        Notification::assertNothingSent();
    }

    public function test_manual_resend_only_for_published_announcements(): void
    {
        $this->announce(['building_id' => $this->house->id]);
        $a = $this->latest();
        $this->actingAs($this->admin)->post($this->url("/announcements/{$a->id}/send"))->assertSessionHas('success');
        $this->assertSame(['owner.house@example.com'], $this->emails());

        $this->announce(['publish_at' => now()->addDay()->format('Y-m-d H:i')]);
        $this->actingAs($this->admin)->post($this->url("/announcements/{$this->latest()->id}/send"))->assertStatus(422);
    }

    public function test_viewing_records_a_read_and_the_notice_pdf_is_free(): void
    {
        $this->announce(['building_id' => $this->block->id]);
        $a = $this->latest();
        $board = $this->addMember($this->tenant, SystemRole::Board);

        $this->actingAs($board)->get($this->url("/announcements/{$a->id}"))->assertOk();
        $this->actingAs($board)->get($this->url("/announcements/{$a->id}"))->assertOk();           // reading twice counts once
        $this->actingAs($this->admin)->get($this->url("/announcements/{$a->id}"))->assertInertia(fn (Assert $p) => $p->where('announcement.reads', 2)->where('announcement.recipients', 3));
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => AnnouncementRead::count()));

        $this->assertSame('free', $this->tenant->fresh()->plan->code);
        $pdf = $this->actingAs($board)->get($this->url("/announcements/{$a->id}/notice"))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_list_order_and_filters(): void
    {
        $this->announce(['title' => 'Обикновено']);
        $this->announce(['title' => 'Закачено', 'pinned' => true, 'building_id' => $this->house->id]);

        $this->actingAs($this->admin)->get($this->url('/announcements'))->assertInertia(fn (Assert $p) => $p->has('announcements.data', 2)->where('announcements.data.0.title', 'Закачено'));
        $this->actingAs($this->admin)->get($this->url("/announcements?building={$this->house->id}"))->assertInertia(fn (Assert $p) => $p->has('announcements.data', 1));
    }

    public function test_permissions_and_tenant_isolation(): void
    {
        $this->announce();
        $a = $this->latest();
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);   // announcements.view
        $board = $this->addMember($this->tenant, SystemRole::Board);       // announcements.view
        $manager = $this->addMember($this->tenant, SystemRole::Manager);   // view + manage
        $owner = $this->addMember($this->tenant, SystemRole::Owner);       // no staff access

        $this->actingAs($cashier)->get($this->url('/announcements'))->assertOk();
        $this->announce(as: $board)->assertForbidden();
        $this->actingAs($board)->delete($this->url("/announcements/{$a->id}"))->assertForbidden();
        $this->announce(as: $manager)->assertRedirect();
        $this->actingAs($owner)->get($this->url('/announcements'))->assertForbidden();

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/announcements/{$a->id}")->assertNotFound();
        $this->actingAs($otherAdmin)->delete("/app/t/{$other->slug}/announcements/{$a->id}")->assertNotFound();
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/announcements/{$a->id}/send")->assertNotFound();
    }

    public function test_existing_staff_roles_received_the_new_view_permission_and_new_tenants_get_it(): void
    {
        $perms = fn (SystemRole $r) => $this->inTenant($this->tenant, fn () => Role::where('key', $r->value)->firstOrFail()->permissions()->pluck('permission')->all());

        foreach ([SystemRole::Admin, SystemRole::Manager, SystemRole::Cashier, SystemRole::Board] as $role) {
            $this->assertContains('announcements.view', $perms($role), $role->value);
        }
        $this->assertNotContains('announcements.view', $perms(SystemRole::Owner));
    }
}
