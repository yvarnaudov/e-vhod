<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Campaigns\CampaignService;
use App\Domain\Fees\ChargeDigest;
use App\Domain\Reminders\ReminderService;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Campaign;
use App\Models\Charge;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\ChargeReminderNotification;
use App\Notifications\NewChargesNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** New-charge digest and overdue reminders reach the owners' accounts (bell), not only their e-mail addresses. */
class ChargeNotificationsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $maria;

    private User $georgi;

    private Building $building;

    private Unit $u1;

    private Unit $g1;

    private Unit $u2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id'), 'settings' => ['reminders' => ['enabled' => true, 'after_days' => 3, 'repeat_days' => 7]]]);
        $this->maria = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create(['email' => 'maria@example.com']));
        $this->georgi = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create(['email' => 'georgi@example.com']));

        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->u1 = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '1', 'ideal_parts' => 50]);
            $this->g1 = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '2', 'ideal_parts' => 25]);
            $this->u2 = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '3', 'ideal_parts' => 25]);
            $maria = Person::factory()->create(['email' => 'maria@example.com', 'user_id' => $this->maria->id]);
            $georgi = Person::factory()->create(['email' => 'georgi@example.com', 'user_id' => $this->georgi->id]);
            Ownership::create(['unit_id' => $this->u1->id, 'person_id' => $maria->id]);
            Ownership::create(['unit_id' => $this->g1->id, 'person_id' => $maria->id]);   // two units, one account
            Ownership::create(['unit_id' => $this->u2->id, 'person_id' => $georgi->id]);
        });
    }

    private function schedule(string $name, int $minor): FeeSchedule
    {
        return $this->inTenant($this->tenant, fn () => FeeSchedule::create([
            'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->value('id'), 'name' => $name,
            'kind' => 'maintenance', 'calc_method' => 'split_by_ideal_parts', 'amount_minor' => $minor, 'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 10,
            'applies_to' => 'all_units', 'active' => true,
        ]));
    }

    private function bell(User $u)
    {
        return $u->notifications()->where('data->tenant_id', $this->tenant->id)->get();
    }

    public function test_the_daily_command_sends_one_digest_per_owner_account_and_never_repeats_it(): void
    {
        $this->schedule('Поддръжка', 10000);
        $this->schedule('Асансьор', 4000);

        $this->artisan('charges:generate', ['--period' => '2026-03'])->assertSuccessful();

        $n = $this->bell($this->maria);
        $this->assertCount(1, $n, 'two schedules, two units — still one notification');
        $this->assertSame('charges', $n[0]->data['category']);
        $this->assertStringContainsString('105,00 €', $n[0]->data['title']);          // (50 + 25) % of 100.00 + (50 + 25) % of 40.00 = 75 + 30
    }

    public function test_the_numbers_and_links_of_the_digest(): void
    {
        $this->schedule('Поддръжка', 10000);   // 100.00 split 50 / 25 / 25
        $this->artisan('charges:generate', ['--period' => '2026-03'])->assertSuccessful();

        $maria = $this->bell($this->maria)->first();
        $this->assertStringContainsString('75,00 €', $maria->data['title']);          // unit 1 (50.00) + unit 2 (25.00)
        $this->assertStringContainsString('50,00 €', $maria->data['body']);
        $this->assertStringStartsWith("/app/t/{$this->tenant->slug}/portal", $maria->data['url']);

        $georgi = $this->bell($this->georgi)->first();
        $this->assertStringContainsString('25,00 €', $georgi->data['title']);
        $this->assertSame("/app/t/{$this->tenant->slug}/portal/units/{$this->u2->id}", $georgi->data['url'], 'a single unit links straight to it');

        $this->artisan('charges:generate', ['--period' => '2026-03'])->assertSuccessful();
        $this->artisan('charges:generate', ['--period' => '2026-04'])->assertSuccessful();   // next month is new news
        $this->assertCount(2, $this->bell($this->maria));
    }

    public function test_charges_that_existed_before_are_not_announced_and_staff_and_strangers_are_not_told(): void
    {
        $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $this->u1->id, 'period' => '2026-01', 'description' => 'старо', 'amount_minor' => 100, 'currency' => 'EUR',
            'due_date' => '2026-01-10', 'status' => 'open', 'paid_minor' => 0, 'notified_at' => now(),
        ]));
        $this->schedule('Поддръжка', 10000);
        $this->artisan('charges:generate', ['--period' => '2026-03'])->assertSuccessful();

        $this->assertCount(0, $this->bell($this->admin));
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => app(ChargeDigest::class)->send() === 0 ? 1 : 0), 'nothing left to announce');
    }

    public function test_the_preference_and_mail_settings_decide_how_an_account_hears_about_it(): void
    {
        $this->maria->forceFill(['notification_preferences' => ['charges' => ['in_app' => false, 'mail' => true]]])->save();
        $this->schedule('Поддръжка', 10000);

        Notification::fake();
        $this->artisan('charges:generate', ['--period' => '2026-03'])->assertSuccessful();

        Notification::assertSentTo($this->maria, NewChargesNotification::class, fn ($n, array $channels) => $channels === ['mail']);
        Notification::assertSentTo($this->georgi, NewChargesNotification::class, fn ($n, array $channels) => $channels === ['database', 'mail']);
    }

    public function test_the_generate_button_and_a_launched_campaign_notify_too(): void
    {
        $this->schedule('Поддръжка', 10000);
        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/charges/generate", ['period' => '2026-03'])->assertRedirect();
        $this->assertCount(1, $this->bell($this->georgi));

        $campaign = $this->inTenant($this->tenant, function () {
            $c = Campaign::create([
                'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'repair')->value('id'), 'name' => 'Покрив',
                'calc_method' => 'split_equal', 'target_minor' => 30000, 'currency' => 'EUR', 'due_date' => '2026-12-31',
            ]);
            app(CampaignService::class)->launch($c);

            return $c;
        });
        $this->assertNotNull($campaign);
        $this->assertCount(2, $this->bell($this->georgi));
    }

    public function test_overdue_reminders_also_reach_the_accounts_and_respect_opting_out_of_the_mail(): void
    {
        $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $this->u1->id, 'period' => '2026-01', 'description' => 'Такса', 'amount_minor' => 2500, 'currency' => 'EUR',
            'due_date' => today()->subDays(10), 'status' => 'open', 'paid_minor' => 0, 'notified_at' => now(),
        ]));
        $this->maria->forceFill(['notification_preferences' => ['charges' => ['in_app' => true, 'mail' => false]]])->save();

        Notification::fake();
        $this->inTenant($this->tenant, fn () => app(ReminderService::class)->run());

        Notification::assertSentTo($this->maria, ChargeReminderNotification::class, fn ($n, array $channels) => $channels === ['database']);
        Notification::assertSentOnDemandTimes(ChargeReminderNotification::class, 0);   // maria@ opted out of charge mail
    }

    public function test_the_reminder_bell_entry_links_to_the_unit(): void
    {
        $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $this->u2->id, 'period' => '2026-01', 'description' => 'Такса', 'amount_minor' => 2500, 'currency' => 'EUR',
            'due_date' => today()->subDays(10), 'status' => 'open', 'paid_minor' => 0, 'notified_at' => now(),
        ]));

        $this->inTenant($this->tenant, fn () => app(ReminderService::class)->run());

        $n = $this->bell($this->georgi)->first();
        $this->assertStringContainsString('25,00 €', $n->data['body']);
        $this->assertSame("/app/t/{$this->tenant->slug}/portal/units/{$this->u2->id}", $n->data['url']);
    }
}
