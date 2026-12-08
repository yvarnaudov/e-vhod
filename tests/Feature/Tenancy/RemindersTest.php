<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Reminders\ReminderService;
use App\Enums\ChargeStatus;
use App\Models\BankAccount;
use App\Models\Building;
use App\Models\Charge;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\ChargeReminderNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class RemindersTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->tenant->update(['settings' => ['reminders' => ['enabled' => true, 'after_days' => 7, 'repeat_days' => 14]]]);

        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->unit = $this->unit('12', ['ivan@example.com', null]);
        });
    }

    /** @param list<?string> $ownerEmails */
    private function unit(string $number, array $ownerEmails): Unit
    {
        $unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => $number]);
        foreach ($ownerEmails as $email) {
            Ownership::create(['unit_id' => $unit->id, 'person_id' => Person::factory()->create(['email' => $email])->id, 'share_numerator' => 1, 'share_denominator' => 2]);
        }

        return $unit;
    }

    private function charge(Unit $unit, int $daysOverdue, int $minor = 2000, ChargeStatus $status = ChargeStatus::Open, int $paid = 0): Charge
    {
        return $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $unit->building_id, 'unit_id' => $unit->id, 'period' => '2026-01', 'description' => "Такса -{$daysOverdue}д", 'amount_minor' => $minor, 'paid_minor' => $paid,
            'currency' => 'EUR', 'due_date' => CarbonImmutable::today()->subDays($daysOverdue), 'status' => $status, 'generated_at' => now(),
        ]));
    }

    private function remind(): int
    {
        return $this->inTenant($this->tenant, fn () => app(ReminderService::class)->run());
    }

    private function sentTo(): array
    {
        $to = [];
        Notification::assertSentOnDemand(ChargeReminderNotification::class, function ($n, $channels, $notifiable) use (&$to) {
            $to[] = $notifiable->routes['mail'];

            return true;
        });

        return $to;
    }

    public function test_reminders_are_off_by_default(): void
    {
        $this->tenant->update(['settings' => []]);
        $this->charge($this->unit, 30);

        $this->assertSame(0, $this->remind());
        Notification::assertNothingSent();
    }

    public function test_a_charge_overdue_long_enough_triggers_one_mail_per_owner_address_and_is_remembered(): void
    {
        $charge = $this->charge($this->unit, 8);

        $this->assertSame(1, $this->remind());                      // the second owner has no e-mail
        $this->assertSame(['ivan@example.com'], $this->sentTo());
        $this->assertNotNull($charge->fresh()->reminded_at);

        Notification::fake();
        $this->assertSame(0, $this->remind());                      // same day: no repeat
        Notification::assertNothingSent();
    }

    public function test_too_recent_or_not_yet_due_charges_do_not_trigger_a_reminder(): void
    {
        $this->charge($this->unit, 3);    // overdue, but less than 7 days
        $this->charge($this->unit, -5);   // not due yet
        $this->charge($this->unit, 30, status: ChargeStatus::Paid, paid: 2000);
        $this->charge($this->unit, 30, status: ChargeStatus::Void);

        $this->assertSame(0, $this->remind());
    }

    public function test_the_mail_lists_every_overdue_charge_and_the_bank_details(): void
    {
        $this->inTenant($this->tenant, fn () => BankAccount::factory()->create(['building_id' => $this->building->id, 'bank_name' => 'Банка ДСК', 'account_holder' => 'ЕС Тест']));
        $old = $this->charge($this->unit, 40, 3000);
        $recent = $this->charge($this->unit, 3, 1500, ChargeStatus::Partial, paid: 500);   // not due for a reminder by itself, but overdue

        $this->remind();

        $lines = [];
        Notification::assertSentOnDemand(ChargeReminderNotification::class, function ($n, $channels, $notifiable) use (&$lines) {
            $lines = $n->toMail($notifiable)->introLines;

            return true;
        });
        $text = implode("\n", $lines);

        $this->assertStringContainsString('30.00 EUR', $text);        // the old charge
        $this->assertStringContainsString('10.00 EUR', $text);        // the partially paid one: outstanding only
        $this->assertStringContainsString('Общо просрочено: 40.00 EUR', $text);
        $this->assertStringContainsString('Банка ДСК', $text);
        $this->assertStringContainsString('Основание за плащане: Апартамент 12', $text);
        $this->assertNotNull($old->fresh()->reminded_at);
        $this->assertNotNull($recent->fresh()->reminded_at);
    }

    public function test_the_reminder_repeats_after_the_configured_interval(): void
    {
        $charge = $this->charge($this->unit, 30);
        $this->remind();

        $this->inTenant($this->tenant, fn () => Charge::query()->update(['reminded_at' => now()->subDays(13)]));
        Notification::fake();
        $this->assertSame(0, $this->remind());

        $this->inTenant($this->tenant, fn () => Charge::query()->update(['reminded_at' => now()->subDays(15)]));
        $this->assertSame(1, $this->remind());
        $this->assertTrue($charge->fresh()->reminded_at->isToday());
    }

    public function test_units_without_a_reachable_owner_are_skipped_and_retried_later(): void
    {
        $nobody = $this->inTenant($this->tenant, fn () => $this->unit('13', [null]));
        $movedOut = $this->inTenant($this->tenant, function () {
            $unit = $this->unit('14', ['former@example.com']);
            Ownership::query()->where('unit_id', $unit->id)->update(['valid_to' => '2020-01-01']);

            return $unit;
        });
        $c1 = $this->charge($nobody, 30);
        $c2 = $this->charge($movedOut, 30);

        $this->assertSame(0, $this->remind());
        $this->assertNull($c1->fresh()->reminded_at);   // not marked: a later owner address will still get the reminder
        $this->assertNull($c2->fresh()->reminded_at);
    }

    public function test_each_unit_gets_its_own_mail(): void
    {
        $this->inTenant($this->tenant, fn () => $this->unit('15', ['petar@example.com']));
        $second = $this->inTenant($this->tenant, fn () => Unit::where('number', '15')->first());
        $this->charge($this->unit, 10);
        $this->charge($second, 10);

        $this->assertSame(2, $this->remind());
        $this->assertEqualsCanonicalizing(['ivan@example.com', 'petar@example.com'], $this->sentTo());
    }

    public function test_reminders_need_the_email_feature(): void
    {
        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => 'feature.email_notifications', 'value' => false]);
        $charge = $this->charge($this->unit, 30);

        $this->assertSame(0, $this->remind());
        $this->assertNull($charge->fresh()->reminded_at);
    }

    public function test_the_command_runs_for_every_active_tenant_and_skips_suspended_ones(): void
    {
        $this->charge($this->unit, 30);

        $suspended = $this->createTenant();
        $suspended->update(['status' => 'suspended', 'settings' => ['reminders' => ['enabled' => true]]]);
        $this->inTenant($suspended, function () {
            $b = Building::factory()->create();
            $u = Unit::factory()->create(['building_id' => $b->id]);
            Ownership::create(['unit_id' => $u->id, 'person_id' => Person::factory()->create(['email' => 'nope@example.com'])->id, 'share_numerator' => 1, 'share_denominator' => 1]);
            Charge::create(['building_id' => $b->id, 'unit_id' => $u->id, 'period' => '2026-01', 'description' => 'x', 'amount_minor' => 100, 'currency' => 'EUR', 'due_date' => today()->subDays(30), 'status' => 'open', 'generated_at' => now()]);
        });

        $this->artisan('charges:remind')->assertSuccessful();

        $this->assertSame(['ivan@example.com'], $this->sentTo());
    }

    public function test_settings_page_saves_the_reminder_rules(): void
    {
        $this->actingAs($this->admin)->put("/app/t/{$this->tenant->slug}/settings", ['name' => 'Орг', 'reminders' => ['enabled' => true, 'after_days' => '10', 'repeat_days' => '30']])->assertSessionHasNoErrors();
        $this->assertSame(['enabled' => true, 'after_days' => 10, 'repeat_days' => 30], $this->inTenant($this->tenant->fresh(), fn () => app(ReminderService::class)->settings()));

        $this->actingAs($this->admin)->put("/app/t/{$this->tenant->slug}/settings", ['name' => 'Орг', 'reminders' => ['after_days' => '0']])->assertSessionHasErrors('reminders.after_days');
    }
}
