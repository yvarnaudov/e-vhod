<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Compliance\DutyReminders;
use App\Enums\AssemblyTemplate;
use App\Enums\OfficerPosition;
use App\Enums\SystemRole;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\DutyReminderNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\SavesBuildings;
use Tests\TestCase;

/** The deadlines ЗУЕС puts on the board: mandates (чл. 19, ал. 2; чл. 23, т. 12а), a professional manager's contract (чл. 19, ал. 8–9), the yearly assembly (чл. 12), the register (чл. 47е). */
class DutyRemindersTest extends TestCase
{
    use CreatesTenants, RefreshDatabase, SavesBuildings;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15 09:00');

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, fn () => $this->building = Building::factory()->create());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function officer(OfficerPosition $position, ?string $to, array $o = []): BuildingOfficer
    {
        return $this->inTenant($this->tenant, fn () => BuildingOfficer::create([
            'building_id' => $this->building->id, 'person_id' => Person::factory()->create(['name' => 'Мария Колева'])->id, 'position' => $position->value, 'valid_to' => $to, ...$o,
        ]));
    }

    /** @return list<array<string, mixed>> */
    private function due(?string $kind = null): array
    {
        return $this->inTenant($this->tenant, fn () => collect(DutyReminders::due())->when($kind, fn ($c) => $c->where('kind', $kind))->values()->all());
    }

    private function days(int $n): string
    {
        return today()->addDays($n)->toDateString();
    }

    // ---- the term of a post ------------------------------------------------------------------------------------

    public function test_a_board_post_is_for_at_most_two_years_but_a_cashier_is_not(): void
    {
        $post = fn (array $o) => $this->saveBuilding($this->admin, $this->tenant, $this->building, ['officers' => [[...['new_person_name' => 'Иван Петров Георгиев', 'position' => 'chairman', 'valid_from' => '2026-01-01', 'valid_to' => '2027-12-31'], ...$o]]]);

        $post([])->assertSessionHasNoErrors();                                                     // just under two years
        $post(['valid_to' => '2028-01-01'])->assertSessionHasNoErrors();                            // exactly two years
        $post(['valid_to' => '2028-01-02'])->assertSessionHasErrors('officers.0.valid_to');           // a day more
        $post(['position' => 'controller', 'valid_to' => '2030-01-01'])->assertSessionHasErrors('officers.0.valid_to');
        $post(['position' => 'cashier', 'valid_to' => '2030-01-01'])->assertSessionHasNoErrors();
        $post(['valid_to' => null])->assertSessionHasNoErrors();                                    // no end entered: nothing to compare
    }

    // ---- mandates ---------------------------------------------------------------------------------------------

    public function test_a_mandate_is_due_in_the_last_45_days_with_the_day_the_meeting_must_be_called(): void
    {
        $this->officer(OfficerPosition::Chairman, $this->days(30));
        $this->officer(OfficerPosition::Controller, $this->days(60));     // too early
        $this->officer(OfficerPosition::Cashier, $this->days(10));        // a cashier has no mandate to elect

        $due = $this->due(DutyReminders::MANDATE);

        $this->assertCount(1, $due);
        $this->assertSame('mandate', $due[0]['key']);
        $this->assertSame(today()->addDays(23)->format('d.m.Y'), $due[0]['params']['convene'], '7 days before it ends');
    }

    public function test_a_mandate_that_ended_recently_stays_in_view_until_somebody_is_elected(): void
    {
        $old = $this->officer(OfficerPosition::Chairman, $this->days(-20));
        $this->assertSame('mandate_ended', $this->due(DutyReminders::MANDATE)[0]['key']);

        $this->officer(OfficerPosition::Chairman, $this->days(700));      // a new chairman after the old one
        $this->assertSame([], $this->due(DutyReminders::MANDATE), 'replaced');

        $this->inTenant($this->tenant, fn () => $old->update(['valid_to' => $this->days(-200)]));
        $this->assertSame([], $this->due(DutyReminders::MANDATE), 'long over: not nagged about');
    }

    public function test_each_end_date_is_reminded_once_and_a_new_date_starts_again(): void
    {
        Notification::fake();
        $officer = $this->officer(OfficerPosition::Chairman, $this->days(20));

        $this->assertSame(1, $this->inTenant($this->tenant, fn () => app(DutyReminders::class)->run()));
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => app(DutyReminders::class)->run()), 'the same date is not reminded twice');
        Notification::assertSentToTimes($this->admin, DutyReminderNotification::class, 1);

        $this->inTenant($this->tenant, fn () => $officer->update(['valid_to' => $this->days(25)]));
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => app(DutyReminders::class)->run()), 'the term was extended: a new date');
    }

    public function test_only_those_who_manage_assemblies_in_that_building_are_told(): void
    {
        Notification::fake();
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $manager = $this->addMember($this->tenant, SystemRole::Manager);
        $other = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $limited = $this->addMember($this->tenant, SystemRole::Manager);
        $this->inTenant($this->tenant, fn () => TenantMembership::where('user_id', $limited->id)->firstOrFail()->applyBuildingScope([$other->id]));

        $this->officer(OfficerPosition::Chairman, $this->days(20));
        $this->inTenant($this->tenant, fn () => app(DutyReminders::class)->run());

        Notification::assertSentTo($this->admin, DutyReminderNotification::class);
        Notification::assertSentTo($manager, DutyReminderNotification::class);
        Notification::assertNotSentTo($cashier, DutyReminderNotification::class);   // no right to manage assemblies
        Notification::assertNotSentTo($limited, DutyReminderNotification::class);   // limited to another building
    }

    // ---- a professional manager's contract ----------------------------------------------------------------------

    public function test_a_professional_managers_contract_is_due_four_months_ahead_and_longer_than_two_years_counts_as_two(): void
    {
        $this->inTenant($this->tenant, fn () => $this->building->update(['professional_manager' => true, 'manager_contract_from' => '2025-01-01', 'manager_contract_to' => '2026-10-01']));
        $due = $this->due(DutyReminders::CONTRACT);
        $this->assertCount(1, $due);
        $this->assertSame('01.10.2026', $due[0]['params']['date']);
        $this->assertSame('01.07.2026', $due[0]['params']['choose'], '3 months before the end');
        $this->assertSame('01.01.2027', $due[0]['params']['until'], 'extended by up to 3 months');

        // 5 years on paper = 2 years in law: it already ended in 2025 and is long out of view
        $this->inTenant($this->tenant, fn () => $this->building->update(['manager_contract_from' => '2023-01-01', 'manager_contract_to' => '2028-01-01']));
        $this->assertSame('2025-01-01', $this->inTenant($this->tenant, fn () => $this->building->fresh()->managerContractEndsOn()->toDateString()));
        $this->assertSame([], $this->due(DutyReminders::CONTRACT));

        $this->inTenant($this->tenant, fn () => $this->building->update(['professional_manager' => false, 'manager_contract_from' => '2025-01-01', 'manager_contract_to' => '2026-10-01']));
        $this->assertSame([], $this->due(DutyReminders::CONTRACT), 'not a professionally managed building');
    }

    public function test_the_contract_dates_are_saved_with_the_registry_and_the_shortening_is_shown(): void
    {
        $save = fn (array $registry) => $this->saveBuilding($this->admin, $this->tenant, $this->building, ['registry' => $registry]);

        $save(['professional_manager' => true, 'manager_contract_from' => '2026-05-01', 'manager_contract_to' => '2026-01-01'])->assertSessionHasErrors('registry.manager_contract_to');
        $save(['professional_manager' => true, 'manager_contract_from' => '2024-01-01', 'manager_contract_to' => '2027-01-01'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url("/buildings/{$this->building->id}/details"))->assertOk()
            ->assertJsonPath('registry.manager_contract_to', '2027-01-01')->assertJsonPath('registry.manager_contract_ends_on', '2026-01-01');
    }

    // ---- the yearly assembly ------------------------------------------------------------------------------------

    private function assembly(string $status, string $on): Assembly
    {
        return $this->inTenant($this->tenant, fn () => Assembly::create([
            'building_id' => $this->building->id, 'type' => 'regular', 'status' => $status, 'scheduled_at' => $on.' 18:00', 'location' => 'Вход А',
        ]));
    }

    public function test_a_year_without_an_assembly_is_called_out_before_and_after_it_is_full(): void
    {
        $this->assertSame([], $this->due(DutyReminders::ASSEMBLY), 'a building entered today');

        $this->inTenant($this->tenant, fn () => $this->building->forceFill(['created_at' => '2025-08-15'])->saveQuietly());
        $this->assertSame([], $this->due(DutyReminders::ASSEMBLY), 'the year is full on 15.08.2026: 61 days away, outside the 60-day lead');

        $this->inTenant($this->tenant, fn () => $this->building->forceFill(['created_at' => '2025-08-14'])->saveQuietly());
        $this->assertSame('assembly', $this->due(DutyReminders::ASSEMBLY)[0]['key'], '60 days away');
    }

    public function test_the_year_is_counted_from_the_last_assembly_that_was_held_and_a_planned_one_answers_it(): void
    {
        $this->inTenant($this->tenant, fn () => $this->building->forceFill(['created_at' => '2020-01-01'])->saveQuietly());
        $this->assertSame('assembly_overdue', $this->due(DutyReminders::ASSEMBLY)[0]['key']);

        $this->assembly('cancelled', '2026-05-01');
        $this->assembly('draft', '2026-05-01');
        $this->assertSame('assembly_overdue', $this->due(DutyReminders::ASSEMBLY)[0]['key'], 'neither a cancelled nor a draft assembly was held');

        $held = $this->assembly('closed', '2025-07-01');   // 11.5 months ago: the year ends in two weeks
        $this->assertSame('assembly', $this->due(DutyReminders::ASSEMBLY)[0]['key']);
        $this->assertSame('01.07.2026', $this->due(DutyReminders::ASSEMBLY)[0]['params']['date']);

        $this->inTenant($this->tenant, fn () => $held->update(['scheduled_at' => '2026-03-01 18:00']));
        $this->assertSame([], $this->due(DutyReminders::ASSEMBLY), 'held three months ago');

        $this->inTenant($this->tenant, fn () => $held->update(['scheduled_at' => '2024-03-01 18:00']));
        $this->assembly('invited', '2026-07-10');
        $this->assertSame([], $this->due(DutyReminders::ASSEMBLY), 'one is on its way');
    }

    // ---- where it shows -----------------------------------------------------------------------------------------

    public function test_the_dashboard_lists_the_deadlines_for_those_who_manage_assemblies(): void
    {
        $this->officer(OfficerPosition::Chairman, $this->days(10));

        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p
            ->has('stats.duties', 1)->where('stats.duties.0.overdue', false)->where('stats.duties.0.text', fn ($t) => str_contains($t, 'Мария Колева')));

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->get($this->url())->assertInertia(fn (Assert $p) => $p->missing('stats.duties'));
    }

    public function test_the_command_runs_for_every_active_organization(): void
    {
        Notification::fake();
        $this->officer(OfficerPosition::Chairman, $this->days(10));
        $suspended = $this->createTenant(User::factory()->create());
        $suspended->update(['status' => 'suspended']);

        $this->artisan('duties:remind')->expectsOutput('Deadlines reminded about: 1.')->assertSuccessful();
        Notification::assertSentToTimes($this->admin, DutyReminderNotification::class, 1);
    }

    // ---- the register (чл. 47е) ---------------------------------------------------------------------------------

    private function election(string $on): Assembly
    {
        return $this->inTenant($this->tenant, fn () => Assembly::create([
            'building_id' => $this->building->id, 'type' => 'regular', 'template' => AssemblyTemplate::BoardElection->value, 'status' => 'closed',
            'scheduled_at' => $on.' 18:00', 'location' => 'Вход А',
        ]));
    }

    private function setToday(string $date): void
    {
        Carbon::setTestNow($date.' 09:00');
        CarbonImmutable::setTestNow($date.' 09:00');
    }

    public function test_the_first_entry_is_due_a_month_after_the_election_until_it_is_handed_in(): void
    {
        $this->assertSame([], $this->due(DutyReminders::REGISTRY), 'no election yet: nothing to report');

        $this->election('2026-06-05');
        $due = $this->due(DutyReminders::REGISTRY);

        $this->assertCount(1, $due);
        $this->assertSame('registry', $due[0]['key']);
        $this->assertSame('2026-07-05', $due[0]['date']->toDateString());
        $this->assertSame(20, $due[0]['params']['days']);
        $this->assertSame('05.06.2026', $due[0]['params']['since']);

        $this->setToday('2026-07-06');
        $this->assertSame('registry_overdue', $this->due(DutyReminders::REGISTRY)[0]['key']);

        $this->inTenant($this->tenant, fn () => $this->building->update(['registry_submitted_on' => today()]));
        $this->assertSame([], $this->due(DutyReminders::REGISTRY), 'handed in');
    }

    public function test_a_change_after_the_entry_is_due_within_14_days_of_it(): void
    {
        $this->inTenant($this->tenant, fn () => $this->building->update(['registry_code' => 'СО-001', 'registered_on' => '2026-06-01', 'registry_submitted_on' => '2026-05-20']));
        $this->assertSame([], $this->due(DutyReminders::REGISTRY), 'entered, nothing changed since');

        $this->officer(OfficerPosition::Cashier, null);           // a new cashier today, 15.06
        $due = $this->due(DutyReminders::REGISTRY);

        $this->assertCount(1, $due);
        $this->assertSame('registry_change', $due[0]['key']);
        $this->assertSame('2026-06-29', $due[0]['date']->toDateString(), '14 days from the change');
        $this->assertSame('15.06.2026', $due[0]['params']['since']);

        $this->setToday('2026-06-30');
        $this->assertSame('registry_change_overdue', $this->due(DutyReminders::REGISTRY)[0]['key']);

        // Handed in after the change: no more waiting on the board, even before the municipality enters it.
        $this->inTenant($this->tenant, fn () => $this->building->update(['registry_submitted_on' => today()]));
        $this->assertSame([], $this->due(DutyReminders::REGISTRY));
    }

    public function test_the_registry_deadline_is_reminded_at_the_start_a_week_before_and_once_late(): void
    {
        Notification::fake();
        $this->election('2026-06-05');                           // deadline 05.07
        $run = fn () => $this->inTenant($this->tenant, fn () => app(DutyReminders::class)->run());

        $this->assertSame(1, $run(), 'at the start');
        $this->assertSame(0, $run());

        $this->setToday('2026-06-28');
        $this->assertSame(1, $run(), 'a week before');
        $this->assertSame(0, $run());

        $this->setToday('2026-07-06');
        $this->assertSame(1, $run(), 'late');
        $this->setToday('2026-07-20');
        $this->assertSame(0, $run(), 'late is said once');

        Notification::assertSentToTimes($this->admin, DutyReminderNotification::class, 3);
    }

    public function test_the_reminder_names_the_deadline_and_the_fine(): void
    {
        $this->election('2026-06-05');

        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p
            ->where('stats.duties', fn ($d) => collect($d)->contains(fn ($x) => str_contains($x['text'], 'Вписване на управителния съвет') && str_contains($x['text'], '05.07.2026'))));

        $body = __('notifications.duty.registry.body', ['building' => 'Блок 1', 'since' => '05.06.2026', 'days' => 20, 'date' => '05.07.2026']);
        $this->assertStringContainsString('глобен', $body);
    }
}
