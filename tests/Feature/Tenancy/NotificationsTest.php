<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Assemblies\AssemblyService;
use App\Entitlements\Entitlement;
use App\Enums\SystemRole;
use App\Models\Announcement;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Entrance;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Signal;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\AnnouncementNotification;
use App\Notifications\AssemblyInvitationNotification;
use App\Notifications\NotificationPreferences;
use App\Notifications\PaymentReceivedNotification;
use App\Notifications\SignalNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** The bell and per-user preferences. Fixture: block with entrances 1 and 2; Maria (owner account) owns a unit in entrance 1. */
class NotificationsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $maria;

    private Building $block;

    private Entrance $e1;

    private Entrance $e2;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);
        $this->maria = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create(['email' => 'maria@example.com']));

        $this->inTenant($this->tenant, function () {
            $this->block = Building::factory()->create();
            $this->e1 = Entrance::create(['building_id' => $this->block->id, 'name' => '1']);
            $this->e2 = Entrance::create(['building_id' => $this->block->id, 'name' => '2']);
            $this->unit = Unit::factory()->create(['building_id' => $this->block->id, 'entrance_id' => $this->e1->id, 'number' => '12']);
            $person = Person::factory()->create(['email' => 'maria@example.com', 'user_id' => $this->maria->id]);
            Ownership::create(['unit_id' => $this->unit->id, 'person_id' => $person->id]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function bell(User $user, ?Tenant $tenant = null)
    {
        return $user->notifications()->where('data->tenant_id', ($tenant ?? $this->tenant)->id)->get();
    }

    private function pay(string $amount = '25.00')
    {
        return $this->actingAs($this->admin)->post($this->url('/payments'), ['unit_id' => $this->unit->id, 'amount' => $amount, 'method' => 'cash', 'received_on' => today()->toDateString()]);
    }

    // ---- events -------------------------------------------------------------------------------------------------

    public function test_a_payment_puts_the_receipt_in_the_owners_bell(): void
    {
        $this->pay('25.00')->assertSessionHasNoErrors();

        $n = $this->bell($this->maria);
        $this->assertCount(1, $n);
        $this->assertStringContainsString('25,00 €', $n[0]->data['title']);
        $this->assertSame('payments', $n[0]->data['category']);
        $this->assertSame($this->tenant->id, $n[0]->data['tenant_id']);
        $this->assertStringStartsWith($this->url('/portal/payments/'), $n[0]->data['url']);
        $this->assertCount(0, $this->bell($this->admin), 'staff who did not own the unit are not told');

        // the link opens the receipt
        $this->actingAs($this->maria)->get($n[0]->data['url'])->assertOk();
    }

    public function test_choosing_no_bell_for_payments_stops_them(): void
    {
        $this->maria->forceFill(['notification_preferences' => ['payments' => ['in_app' => false, 'mail' => true]]])->save();

        $this->pay()->assertSessionHasNoErrors();

        $this->assertCount(0, $this->bell($this->maria));
    }

    public function test_announcements_notify_the_linked_audience_once(): void
    {
        $post = fn (array $o = []) => $this->actingAs($this->admin)->post($this->url('/announcements'), ['title' => 'Вода', 'body' => 'Спиране', ...$o]);

        $post(['building_id' => $this->block->id, 'entrance_id' => $this->e2->id, 'title' => 'Вход 2'])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->bell($this->maria), 'entrance 2 is not hers');

        $post(['building_id' => $this->block->id, 'entrance_id' => $this->e1->id, 'title' => 'Вход 1']);
        $post(['title' => 'За всички']);

        $this->assertEqualsCanonicalizing(['Вход 1', 'За всички'], $this->bell($this->maria)->pluck('data.title')->all());
        $this->assertSame('announcements', $this->bell($this->maria)->first()->data['category']);

        $this->artisan('announcements:send-due')->assertSuccessful();
        $this->assertCount(2, $this->bell($this->maria), 'the hourly command does not repeat them');
        $this->assertNotNull(Announcement::withoutGlobalScopes()->where('title', 'За всички')->value('notified_at'));
    }

    public function test_scheduled_announcements_notify_when_they_go_live(): void
    {
        $this->actingAs($this->admin)->post($this->url('/announcements'), ['title' => 'По-късно', 'body' => 'x', 'publish_at' => now()->addHours(3)->format('Y-m-d H:i')])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->bell($this->maria));

        $this->travel(4)->hours();
        $this->artisan('announcements:send-due')->assertSuccessful();

        $this->assertSame(['По-късно'], $this->bell($this->maria)->pluck('data.title')->all());
    }

    public function test_the_reporter_account_is_told_about_status_changes(): void
    {
        $signal = $this->inTenant($this->tenant, function () {
            $person = Person::where('user_id', $this->maria->id)->firstOrFail();

            return Signal::create([
                'building_id' => $this->block->id, 'reporter_person_id' => $person->id, 'reported_by_user_id' => $this->maria->id,
                'category' => 'other', 'title' => 'Лампа', 'priority' => 'normal', 'status' => 'new',
            ]);
        });

        $this->actingAs($this->admin)->post($this->url("/signals/{$signal->id}/status"), ['status' => 'in_progress'])->assertSessionHasNoErrors();

        $n = $this->bell($this->maria);
        $this->assertCount(1, $n);
        $this->assertSame('signals', $n[0]->data['category']);
        $this->assertSame($this->url("/portal/signals/{$signal->id}"), $n[0]->data['url'], 'a portal user is sent to the portal page');
    }

    public function test_assembly_invitations_reach_owner_accounts_in_the_bell_only(): void
    {
        $assembly = $this->inTenant($this->tenant, fn () => Assembly::create([
            'building_id' => $this->block->id, 'type' => 'regular', 'status' => 'invited', 'scheduled_at' => now()->addDays(10), 'location' => 'Вход А',
        ]));

        Notification::fake();
        $this->inTenant($this->tenant, fn () => app(AssemblyService::class)->sendInvitations($assembly));

        Notification::assertSentOnDemand(AssemblyInvitationNotification::class);                        // the address mail
        Notification::assertSentTo($this->maria, AssemblyInvitationNotification::class, fn ($n, array $channels) => $channels === ['database']);
    }

    public function test_mail_goes_to_contact_addresses_unless_the_account_behind_them_opted_out(): void
    {
        $this->maria->forceFill(['notification_preferences' => ['announcements' => ['in_app' => true, 'mail' => false]]])->save();
        Notification::fake();

        $this->actingAs($this->admin)->post($this->url('/announcements'), ['title' => 'Вода', 'body' => 'x', 'notify_by_email' => true])->assertSessionHasNoErrors();

        Notification::assertSentTo($this->maria, AnnouncementNotification::class, fn ($n, array $channels) => $channels === ['database']);
        Notification::assertSentOnDemandTimes(AnnouncementNotification::class, 0); // maria@example.com is the only address, and she opted out
    }

    public function test_the_portal_counts_unread_announcements_of_the_users_own_buildings(): void
    {
        $post = fn (array $o) => $this->actingAs($this->admin)->post($this->url('/announcements'), ['body' => 'x', ...$o]);
        $post(['title' => 'Вход 1', 'building_id' => $this->block->id, 'entrance_id' => $this->e1->id]);
        $post(['title' => 'Вход 2', 'building_id' => $this->block->id, 'entrance_id' => $this->e2->id]);   // not hers
        $post(['title' => 'За всички']);

        $unread = fn () => $this->actingAs($this->maria)->get($this->url('/portal'))->viewData('page')['props']['unreadAnnouncements'];
        $this->assertSame(2, $unread());

        $first = Announcement::withoutGlobalScopes()->where('title', 'Вход 1')->firstOrFail();
        $this->actingAs($this->maria)->get($this->url("/portal/announcements/{$first->id}"))->assertOk();
        $this->assertSame(1, $unread());

        $this->actingAs($this->admin)->get($this->url('/'))->assertInertia(fn (Assert $p) => $p->where('unreadAnnouncements', 0)); // staff without a linked person
    }

    // ---- the bell -----------------------------------------------------------------------------------------------

    private function note(User $user, array $data = [], ?Tenant $tenant = null): DatabaseNotification
    {
        $tenant ??= $this->tenant;

        return $user->notifications()->create([
            'id' => (string) Str::uuid(), 'type' => PaymentReceivedNotification::class,
            'data' => $data + ['title' => 'Тест', 'body' => null, 'url' => "/app/t/{$tenant->slug}/portal", 'category' => 'payments', 'tenant_id' => $tenant->id],
        ]);
    }

    public function test_the_bell_shows_only_the_current_organization_and_counts_unread(): void
    {
        $other = $this->createTenant($this->maria);
        $mine = $this->note($this->maria, ['title' => 'Тук']);
        $this->note($this->maria, ['title' => 'Там'], $other);
        $this->note($this->maria, ['title' => 'Прочетено'])->markAsRead();

        $this->actingAs($this->maria)->get($this->url('/notifications'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('notifications.data', 2)->where('unreadNotifications', 1)->etc());
        $this->actingAs($this->maria)->get($this->url('/portal'))->assertInertia(fn (Assert $p) => $p->where('unreadNotifications', 1));
        $this->actingAs($this->maria)->get("/app/t/{$other->slug}")->assertInertia(fn (Assert $p) => $p->where('unreadNotifications', 1));

        $this->assertNull($mine->fresh()->read_at);
    }

    public function test_a_bell_entry_stored_before_the_move_behind_app_still_opens(): void
    {
        $n = $this->note($this->maria, ['url' => "/t/{$this->tenant->slug}/portal/announcements"]);

        $this->actingAs($this->maria)->get($this->url("/notifications/{$n->id}"))->assertRedirect($this->url('/portal/announcements'));
        $this->assertNotNull($n->fresh()->read_at);
    }

    public function test_opening_marks_it_read_and_goes_where_it_points(): void
    {
        $n = $this->note($this->maria, ['url' => $this->url('/portal/announcements')]);

        $this->actingAs($this->maria)->get($this->url("/notifications/{$n->id}"))->assertRedirect($this->url('/portal/announcements'));
        $this->assertNotNull($n->fresh()->read_at);
    }

    public function test_a_link_outside_the_organization_is_never_followed(): void
    {
        $evil = $this->note($this->maria, ['url' => 'https://evil.example/phish']);
        $foreign = $this->note($this->maria, ['url' => '/app/t/other-org/portal']);

        $this->actingAs($this->maria)->get($this->url("/notifications/{$evil->id}"))->assertRedirect($this->url('/notifications'));
        $this->actingAs($this->maria)->get($this->url("/notifications/{$foreign->id}"))->assertRedirect($this->url('/notifications'));
    }

    public function test_nobody_can_open_or_clear_someone_elses_notifications(): void
    {
        $n = $this->note($this->maria);
        $stranger = $this->addMember($this->tenant, SystemRole::Resident, User::factory()->create());

        $this->actingAs($stranger)->get($this->url("/notifications/{$n->id}"))->assertNotFound();
        $this->actingAs($stranger)->post($this->url('/notifications/read-all'))->assertRedirect();

        $this->assertNull($n->fresh()->read_at);
        $this->actingAs($stranger)->get($this->url('/notifications'))->assertInertia(fn (Assert $p) => $p->has('notifications.data', 0));
    }

    public function test_mark_all_read_only_touches_the_current_organization(): void
    {
        $other = $this->createTenant($this->maria);
        $a = $this->note($this->maria);
        $b = $this->note($this->maria, [], $other);

        $this->actingAs($this->maria)->post($this->url('/notifications/read-all'))->assertRedirect();

        $this->assertNotNull($a->fresh()->read_at);
        $this->assertNull($b->fresh()->read_at);
    }

    // ---- preferences --------------------------------------------------------------------------------------------

    public function test_everything_is_on_by_default_and_choices_are_saved(): void
    {
        $this->actingAs($this->maria)->get($this->url('/notifications/preferences'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('categories', 9)->where('matrix.signals.in_app', true)->where('matrix.signals.mail', true)->where('mail_available', true));

        $this->actingAs($this->maria)->put($this->url('/notifications/preferences'), [
            'preferences' => ['signals' => ['in_app' => true, 'mail' => false], 'payments' => ['in_app' => false, 'mail' => false]],
        ])->assertSessionHasNoErrors();

        $this->assertFalse(NotificationPreferences::allows($this->maria->fresh(), 'signals', 'mail'));
        $this->assertTrue(NotificationPreferences::allows($this->maria->fresh(), 'signals', 'in_app'));
        $this->assertFalse(NotificationPreferences::allows($this->maria->fresh(), 'payments', 'in_app'));
        $this->assertTrue(NotificationPreferences::allows($this->maria->fresh(), 'contracts', 'mail'), 'a category left out of the submission keeps its value');
    }

    public function test_channels_follow_the_choice_and_the_organizations_mail_entitlement(): void
    {
        $signal = $this->inTenant($this->tenant, fn () => Signal::create(['building_id' => $this->block->id, 'category' => 'other', 'title' => 'Т', 'priority' => 'normal', 'status' => 'new']));
        $via = fn () => $this->inTenant($this->tenant, fn () => (new SignalNotification($signal, 'new'))->via($this->maria->fresh()));

        $this->assertSame(['database', 'mail'], $via());

        $this->maria->forceFill(['notification_preferences' => ['signals' => ['in_app' => false, 'mail' => true]]])->save();
        $this->assertSame(['mail'], $via());

        $this->maria->forceFill(['notification_preferences' => ['signals' => ['in_app' => true, 'mail' => false]]])->save();
        $this->assertSame(['database'], $via());

        $this->maria->forceFill(['notification_preferences' => null])->save();
        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => Entitlement::EMAIL_NOTIFICATIONS, 'value' => false]);
        $this->assertSame(['database'], $via(), 'an organization without e-mail notifications still has the bell');

        $this->assertSame(['mail'], (new SignalNotification($signal, 'status'))->via(new AnonymousNotifiable));
    }

    public function test_a_database_notification_is_stored_with_a_uuid_and_its_tenant(): void
    {
        $this->pay();

        $row = DatabaseNotification::firstOrFail();
        $this->assertTrue(Str::isUuid($row->id));
        $this->assertTrue(Str::isUuid($row->notifiable_id));
        $this->assertSame($this->tenant->id, $row->data['tenant_id']);
    }
}
