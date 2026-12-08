<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Compliance\BoardRegistration;
use App\Enums\OfficerPosition;
use App\Enums\SystemRole;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\SavesBuildings;
use Tests\TestCase;

/** ЗУЕС чл. 47е and чл. 13, ал. 7: the board's entry in the register of the етажна собственост and its e-mail on the invitation. */
class BoardRegistrationTest extends TestCase
{
    use CreatesTenants, RefreshDatabase, SavesBuildings;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create(), 'Домоуправление Витоша');
        $this->inTenant($this->tenant, fn () => $this->building = Building::factory()->create());
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function officer(OfficerPosition $position, array $person = [], array $o = []): BuildingOfficer
    {
        return $this->inTenant($this->tenant, fn () => BuildingOfficer::create([
            'building_id' => $this->building->id, 'person_id' => Person::factory()->create($person)->id, 'position' => $position->value, ...$o,
        ]));
    }

    private function repairFee(int $minor = 500): FeeSchedule
    {
        return $this->inTenant($this->tenant, fn () => FeeSchedule::create([
            'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'repair')->value('id'),
            'name' => 'Ремонт и обновяване', 'kind' => 'repair_fund', 'calc_method' => 'split_by_ideal_parts', 'amount_minor' => $minor,
            'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => true,
        ]));
    }

    private function saveRegistry(User $user, array $registry): TestResponse
    {
        return $this->saveBuilding($user, $this->tenant, $this->building, ['registry' => $registry]);
    }

    private function registration(): array
    {
        return $this->inTenant($this->tenant, fn () => BoardRegistration::for($this->building->fresh()));
    }

    public function test_the_registry_data_is_saved_validated_and_only_for_those_who_manage_buildings(): void
    {
        $this->saveRegistry($this->admin, ['board_email' => 'не-имейл'])->assertSessionHasErrors('registry.board_email');
        $this->saveRegistry($this->admin, ['registry_code' => 'СО-001'])->assertSessionHasErrors('registry.registered_on');
        $this->saveRegistry($this->admin, ['registry_code' => 'СО-001', 'registered_on' => today()->addDay()->toDateString()])->assertSessionHasErrors('registry.registered_on');

        $this->saveRegistry($this->admin, [
            'cadastre_id' => '68134.501.1', 'board_email' => 'es@example.com', 'registry_code' => 'СО-001', 'registered_on' => '2026-03-02', 'professional_manager' => true,
        ])->assertRedirect();

        $b = $this->inTenant($this->tenant, fn () => $this->building->fresh());
        $this->assertSame(['68134.501.1', 'es@example.com', 'СО-001', '2026-03-02', true], [$b->cadastre_id, $b->board_email, $b->registry_code, $b->registered_on->toDateString(), $b->professional_manager]);

        $this->saveRegistry($this->admin, ['professional_manager' => false])->assertRedirect();
        $this->assertFalse($this->inTenant($this->tenant, fn () => $this->building->fresh()->professional_manager));

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->saveRegistry($cashier, ['board_email' => 'x@example.com'])->assertForbidden();
    }

    public function test_the_bulstat_of_the_building_is_nine_or_thirteen_digits_and_can_be_cleared(): void
    {
        foreach (['12345678', '1234567890', '17654321A', '176 543 210', 'BG176543210'] as $bad) {
            $this->saveRegistry($this->admin, ['bulstat' => $bad])->assertSessionHasErrors(['registry.bulstat' => __('buildings.bulstat_invalid')]);
        }
        $this->assertNull($this->inTenant($this->tenant, fn () => $this->building->fresh()->bulstat));

        foreach (['176543210', '1765432100015'] as $good) {
            $this->saveRegistry($this->admin, ['bulstat' => $good])->assertSessionHasNoErrors();
            $this->assertSame($good, $this->inTenant($this->tenant, fn () => $this->building->fresh()->bulstat));
        }

        $this->actingAs($this->admin)->get($this->url("/buildings/{$this->building->id}/details"))->assertOk()->assertJsonPath('registry.bulstat', '1765432100015');

        $this->saveRegistry($this->admin, ['bulstat' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->inTenant($this->tenant, fn () => $this->building->fresh()->bulstat));
    }

    public function test_it_is_not_reachable_across_organizations(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());

        $this->actingAs($otherAdmin)->put("/app/t/{$other->slug}/buildings/{$this->building->id}", ['name' => 'X', 'address' => 'X', 'registry' => ['board_email' => 'x@example.com']])
            ->assertNotFound();
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/buildings/{$this->building->id}/registry-sheet")->assertNotFound();
    }

    public function test_it_lists_what_the_register_still_needs(): void
    {
        $this->assertSame(['cadastre_id', 'board', 'controller', 'cashier', 'board_email', 'repair_fund', 'units'], $this->registration()['missing']);

        $this->inTenant($this->tenant, fn () => $this->building->update(['cadastre_id' => '68134.501.1', 'board_email' => 'es@example.com']));
        $this->officer(OfficerPosition::Chairman, ['name' => 'Иван Петров', 'phone' => null]);
        $this->assertContains('phone', $this->registration()['missing'], 'a board without a phone number');

        $this->officer(OfficerPosition::BoardMember, ['phone' => '0888111222']);
        $this->officer(OfficerPosition::Controller);
        $this->officer(OfficerPosition::Cashier);
        $this->repairFee();
        $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id]));

        $this->assertSame([], $this->registration()['missing']);
    }

    public function test_a_professional_manager_takes_the_place_of_the_board(): void
    {
        $this->inTenant($this->tenant, fn () => $this->building->update(['professional_manager' => true]));

        $missing = $this->registration()['missing'];
        $this->assertNotContains('board', $missing);
        $this->assertNotContains('phone', $missing);
        $this->assertContains('board_email', $missing, 'the registered e-mail is still needed for the invitations');
    }

    public function test_posts_that_have_ended_or_not_started_are_not_in_the_register(): void
    {
        $this->officer(OfficerPosition::Chairman, [], ['valid_to' => '2020-01-01']);
        $this->officer(OfficerPosition::Manager, [], ['valid_from' => today()->addMonth()->toDateString()]);

        $this->assertSame([], $this->registration()['board']);
        $this->assertContains('board', $this->registration()['missing']);
    }

    public function test_the_repair_fund_amount_is_the_sum_of_the_active_fees(): void
    {
        $this->repairFee(500);
        $inactive = $this->repairFee(250);
        $this->inTenant($this->tenant, fn () => $inactive->update(['active' => false]));
        $this->repairFee(700);

        $this->assertSame(1200, $this->registration()['repair_fund_minor']);
    }

    public function test_the_state_goes_from_not_registered_to_registered_to_changed(): void
    {
        $this->assertSame(BoardRegistration::NOT_REGISTERED, $this->registration()['state']);

        $this->officer(OfficerPosition::Chairman);
        $this->inTenant($this->tenant, fn () => $this->building->update(['registry_code' => 'СО-001', 'registered_on' => today()]));
        $this->assertSame(BoardRegistration::REGISTERED, $this->registration()['state'], 'registered today, nothing changed since');

        // A post is added after the registration: the municipality has to be told.
        CarbonImmutable::setTestNow(today()->addDays(3));
        Carbon::setTestNow(today()->addDays(3));
        $this->officer(OfficerPosition::Cashier);
        $this->assertSame(BoardRegistration::CHANGED, $this->registration()['state']);

        // Registering again (the municipality entered the change) clears it.
        $this->inTenant($this->tenant, fn () => $this->building->update(['registered_on' => today()]));
        $this->assertSame(BoardRegistration::REGISTERED, $this->registration()['state']);

        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    public function test_a_changed_repair_fund_amount_counts_as_a_change_too(): void
    {
        $fee = $this->repairFee();
        $this->inTenant($this->tenant, fn () => $this->building->update(['registered_on' => today()->subDays(5)]));
        $this->assertSame(BoardRegistration::CHANGED, $this->registration()['state'], 'the fee was saved after the registration date');

        $this->inTenant($this->tenant, fn () => $this->building->update(['registered_on' => today()]));
        $this->assertSame(BoardRegistration::REGISTERED, $this->registration()['state']);
        $this->assertNotNull($fee->id);
    }

    public function test_the_building_modal_gets_the_registry_and_the_sheet_is_a_pdf(): void
    {
        $this->actingAs($this->admin)->get($this->url("/buildings/{$this->building->id}/details"))->assertOk()
            ->assertJsonPath('registry.state', 'not_registered')->assertJsonPath('registry.missing.0', 'cadastre_id')->assertJsonPath('registry.professional_manager', false);

        $pdf = $this->actingAs($this->admin)->get($this->url("/buildings/{$this->building->id}/registry-sheet"))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_the_sheet_carries_everything_the_register_holds(): void
    {
        $this->inTenant($this->tenant, fn () => $this->building->update(['cadastre_id' => '68134.501.1', 'board_email' => 'es@example.com', 'registry_code' => 'СО-001']));
        $this->officer(OfficerPosition::Chairman, ['name' => 'Иван Петров Георгиев', 'phone' => '0888111222', 'email' => 'ivan@example.com']);
        $this->officer(OfficerPosition::Cashier, ['name' => 'Мария Колева Петрова']);
        $this->repairFee(1250);
        $this->inTenant($this->tenant, fn () => Unit::factory()->count(3)->create(['building_id' => $this->building->id]));

        $html = $this->inTenant($this->tenant, fn () => view('buildings.registry-sheet', [
            'building' => $this->building->fresh(), 'tenant' => $this->tenant, 'registration' => BoardRegistration::for($this->building->fresh()), 'repairFund' => '12.50',
        ])->render());

        foreach (['68134.501.1', 'СО-001', 'es@example.com', 'Иван Петров Георгиев', '0888111222', 'ivan@example.com', 'Мария Колева Петрова', '12.50', '>3<'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    public function test_the_sheet_names_the_professional_manager_instead_of_the_board(): void
    {
        $this->tenant->update(['legal_name' => 'Домоуправление Витоша ЕООД', 'eik' => '123456789', 'is_professional_manager' => true, 'manager_register_number' => 'ПУ-2025-0042']);
        $this->inTenant($this->tenant, fn () => $this->building->update(['professional_manager' => true]));
        $this->officer(OfficerPosition::Chairman, ['name' => 'Не трябва да се вижда']);

        $html = $this->inTenant($this->tenant, fn () => view('buildings.registry-sheet', [
            'building' => $this->building->fresh(), 'tenant' => $this->tenant->fresh(), 'registration' => BoardRegistration::for($this->building->fresh()), 'repairFund' => '0.00',
        ])->render());

        $this->assertStringContainsString('Домоуправление Витоша ЕООД', $html);
        $this->assertStringContainsString('ПУ-2025-0042', $html);
        $this->assertStringNotContainsString('Не трябва да се вижда', $html);
    }

    public function test_the_assembly_page_warns_when_the_board_has_no_registered_e_mail(): void
    {
        $assembly = $this->inTenant($this->tenant, fn () => Assembly::create([
            'building_id' => $this->building->id, 'type' => 'regular', 'status' => 'draft', 'scheduled_at' => '2027-03-10 18:00', 'location' => 'Вход А',
            'quorum_required_bp' => 5100, 'majority_bp' => 5000, 'notice_days' => 7, 'repeat_delay_minutes' => 60, 'repeat_quorum_bp' => 2600,
        ]));

        $this->actingAs($this->admin)->get($this->url("/assemblies/{$assembly->id}"))->assertInertia(fn (Assert $p) => $p->where('assembly.board_email_missing', true));

        $this->inTenant($this->tenant, fn () => $this->building->update(['board_email' => 'es@example.com']));
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$assembly->id}"))->assertInertia(fn (Assert $p) => $p->where('assembly.board_email_missing', false));
    }

    public function test_the_dashboard_reminds_those_who_run_the_building(): void
    {
        $this->actingAs($this->admin)->post($this->url('/active-building'), ['building_id' => $this->building->id]);
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('structure.registry', 'not_registered'));

        $this->inTenant($this->tenant, fn () => $this->building->update(['registry_code' => 'СО-001', 'registered_on' => today()]));
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('structure.registry', null));

        $this->inTenant($this->tenant, fn () => $this->building->update(['registered_on' => null]));
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->post($this->url('/active-building'), ['building_id' => $this->building->id]);
        $this->actingAs($cashier)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('structure.registry', null)->has('structure'));
    }
}
