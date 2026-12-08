<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Assemblies\AssemblyService;
use App\Domain\Compliance\BoardRegistration;
use App\Enums\AssemblyStatus;
use App\Enums\AssemblyTemplate;
use App\Enums\OfficerPosition;
use App\Enums\SystemRole;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\SavesBuildings;
use Tests\TestCase;

/** The way to the register: the ready agenda for the election of the board, the package for the municipality and the follow-up of what was handed in. */
class RegistryPackageTest extends TestCase
{
    use CreatesTenants, RefreshDatabase, SavesBuildings;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create(), 'Домоуправление Витоша');
        $this->inTenant($this->tenant, fn () => $this->building = Building::factory()->create(['city' => 'София', 'address' => 'ул. Родопи 5', 'board_email' => 'es@example.com']));
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function officer(OfficerPosition $position, string $name): void
    {
        $this->inTenant($this->tenant, fn () => BuildingOfficer::create(['building_id' => $this->building->id, 'person_id' => Person::factory()->create(['name' => $name])->id, 'position' => $position->value]));
    }

    private function newElection(array $data = []): Assembly
    {
        $response = $this->actingAs($this->admin)->post($this->url('/assemblies'), [
            'building_id' => $this->building->id, 'type' => 'extraordinary', 'template' => 'board_election', 'scheduled_at' => '2027-03-10 18:00', 'location' => 'Вход А', ...$data,
        ]);
        $response->assertSessionHasNoErrors();

        return $this->inTenant($this->tenant, fn () => Assembly::latest('created_at')->firstOrFail());
    }

    private function close(Assembly $assembly): void
    {
        $this->inTenant($this->tenant, fn () => $assembly->forceFill(['status' => AssemblyStatus::Closed, 'closed_at' => now(), 'quorum_reached' => true])->save());
    }

    public function test_a_meeting_made_from_the_template_has_the_agenda_ready(): void
    {
        $assembly = $this->newElection();

        $this->assertSame(AssemblyTemplate::BoardElection, $assembly->template);
        $items = $this->inTenant($this->tenant, fn () => $assembly->items()->get());
        $this->assertCount(5, $items);
        $this->assertSame([1, 2, 3, 4, 5], $items->pluck('position')->all());
        $this->assertSame(['majority_of_present'], $items->pluck('decision_type')->map->value->unique()->all());
        $this->assertStringContainsString('………', $items[0]->proposal_text, 'nobody is named yet, so the line is left to complete');
        $this->assertStringContainsString('БУЛСТАТ', $items[4]->title);
    }

    public function test_the_agenda_is_filled_in_from_what_the_building_holds(): void
    {
        $this->officer(OfficerPosition::Chairman, 'Иван Петров Георгиев');
        $this->officer(OfficerPosition::Cashier, 'Мария Колева Петрова');
        $this->inTenant($this->tenant, fn () => FeeSchedule::create([
            'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'repair')->value('id'),
            'name' => 'Ремонт и обновяване', 'kind' => 'repair_fund', 'calc_method' => 'split_by_ideal_parts', 'amount_minor' => 1250,
            'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => true,
        ]));

        $items = $this->inTenant($this->tenant, fn () => $this->newElection()->items()->get());

        $this->assertStringContainsString('Иван Петров Георгиев', $items[0]->proposal_text);
        $this->assertStringContainsString('Мария Колева Петрова', $items[2]->proposal_text);
        $this->assertStringContainsString('12.50', $items[3]->proposal_text);
    }

    public function test_a_meeting_without_a_template_has_no_agenda_and_the_template_is_not_changed_afterwards(): void
    {
        $this->actingAs($this->admin)->post($this->url('/assemblies'), [
            'building_id' => $this->building->id, 'type' => 'regular', 'scheduled_at' => '2027-03-10 18:00', 'location' => 'Вход А',
        ])->assertSessionHasNoErrors();
        $plain = $this->inTenant($this->tenant, fn () => Assembly::firstOrFail());
        $this->assertNull($plain->template);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => $plain->items()->count()));

        $this->actingAs($this->admin)->put($this->url("/assemblies/{$plain->id}"), [
            'building_id' => $this->building->id, 'type' => 'regular', 'template' => 'board_election', 'scheduled_at' => '2027-03-11 18:00', 'location' => 'Вход Б',
        ])->assertSessionHasNoErrors();
        $this->assertNull($this->inTenant($this->tenant, fn () => $plain->fresh()->template));
        $this->assertSame('Вход Б', $this->inTenant($this->tenant, fn () => $plain->fresh()->location));
    }

    public function test_an_unknown_template_is_refused(): void
    {
        $this->actingAs($this->admin)->post($this->url('/assemblies'), [
            'building_id' => $this->building->id, 'type' => 'regular', 'template' => 'nope', 'scheduled_at' => '2027-03-10 18:00', 'location' => 'Вход А',
        ])->assertSessionHasErrors('template');
    }

    public function test_the_create_page_offers_the_template_and_remembers_the_choice_from_the_link(): void
    {
        $this->actingAs($this->admin)->get($this->url('/assemblies/create?building='.$this->building->id.'&template=board_election'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('defaults.template', 'board_election')->where('templates.0.value', 'board_election'));
    }

    public function test_the_package_is_a_pdf_with_and_without_a_protocol(): void
    {
        $pdf = $this->actingAs($this->admin)->get($this->url("/buildings/{$this->building->id}/registry-package"))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->close($this->newElection());
        $this->actingAs($this->admin)->get($this->url("/buildings/{$this->building->id}/registry-package"))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_the_package_holds_the_notice_the_sheet_and_the_certified_protocol(): void
    {
        $this->officer(OfficerPosition::Chairman, 'Иван Петров Георгиев');
        $election = $this->newElection();
        $this->close($election);

        $html = $this->inTenant($this->tenant, function () {
            $registration = BoardRegistration::for($this->building->fresh());

            return view('buildings.registry-package', [
                'building' => $this->building->fresh(), 'tenant' => $this->tenant->fresh(), 'registration' => $registration, 'repairFund' => '0.00',
                ...app(AssemblyService::class)->documentData($registration['election'], copy: true),
            ])->render();
        });

        foreach (['Кмета на Община София', 'ул. Родопи 5', '10.03.2027', 'es@example.com', 'Иван Петров Георгиев', 'Избор на управителен съвет', 'Вярно с оригинала'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertSame(2, substr_count($html, 'page-break-before'));
    }

    public function test_without_a_closed_election_the_notice_says_to_attach_the_protocol(): void
    {
        $this->newElection(); // still a draft

        $html = $this->inTenant($this->tenant, fn () => view('buildings.registry-package', [
            'building' => $this->building->fresh(), 'tenant' => $this->tenant->fresh(), 'registration' => BoardRegistration::for($this->building->fresh()), 'repairFund' => '0.00', 'assembly' => null,
        ])->render());

        $this->assertStringContainsString('още няма приключено събрание', $html);
        $this->assertSame(1, substr_count($html, 'page-break-before'));
    }

    public function test_the_package_is_for_those_who_see_buildings_and_not_across_organizations(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/buildings/{$this->building->id}/registry-package")->assertNotFound();

        // another organization's election is not this building's protocol
        $this->inTenant($other, function () {
            $b = Building::factory()->create();
            Assembly::create(['building_id' => $b->id, 'type' => 'extraordinary', 'template' => 'board_election', 'status' => 'closed', 'scheduled_at' => '2027-03-10 18:00', 'location' => 'X']);
        });
        $this->assertNull($this->inTenant($this->tenant, fn () => BoardRegistration::for($this->building)['election']));
    }

    public function test_the_state_follows_what_was_handed_in_and_the_month_runs_from_the_meeting(): void
    {
        $this->assertNull($this->inTenant($this->tenant, fn () => BoardRegistration::for($this->building->fresh())['deadline']), 'no election, no deadline');

        $election = $this->newElection(['scheduled_at' => '2027-01-31 18:00']);
        $this->assertNull($this->inTenant($this->tenant, fn () => BoardRegistration::for($this->building->fresh())['deadline']), 'the meeting is not closed yet');
        $this->assertSame($election->id, $this->inTenant($this->tenant, fn () => BoardRegistration::planned($this->building)->id));

        $this->close($election);
        $registration = $this->inTenant($this->tenant, fn () => BoardRegistration::for($this->building->fresh()));
        $this->assertSame('2027-02-28', $registration['deadline']->toDateString());
        $this->assertSame(BoardRegistration::NOT_REGISTERED, $registration['state']);
        $this->assertNull($this->inTenant($this->tenant, fn () => BoardRegistration::planned($this->building)));

        $this->inTenant($this->tenant, fn () => $this->building->update(['registry_submitted_on' => '2027-02-10', 'registry_submitted_no' => 'ВХ-1234']));
        $registration = $this->inTenant($this->tenant, fn () => BoardRegistration::for($this->building->fresh()));
        $this->assertSame(BoardRegistration::SUBMITTED, $registration['state']);
        $this->assertNull($registration['deadline'], 'handed in in time');

        $this->inTenant($this->tenant, fn () => $this->building->update(['registry_code' => 'СО-001', 'registered_on' => today()]));
        $this->assertSame(BoardRegistration::REGISTERED, $this->inTenant($this->tenant, fn () => BoardRegistration::for($this->building->fresh())['state']));
    }

    public function test_the_submission_is_saved_with_the_registry_and_shown_to_the_modal(): void
    {
        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['registry' => ['registry_submitted_on' => today()->addDay()->toDateString()]])
            ->assertSessionHasErrors('registry.registry_submitted_on');

        $this->saveBuilding($this->admin, $this->tenant, $this->building, ['registry' => ['registry_submitted_on' => $on = today()->subDays(3)->toDateString(), 'registry_submitted_no' => 'ВХ-1234']])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url("/buildings/{$this->building->id}/details"))->assertOk()
            ->assertJsonPath('registry.registry_submitted_on', $on)->assertJsonPath('registry.registry_submitted_no', 'ВХ-1234')
            ->assertJsonPath('registry.state', 'submitted')->assertJsonPath('registry.can_assemblies', true)->assertJsonPath('registry.election', null);
    }

    public function test_the_modal_points_to_the_meeting_and_the_cashier_cannot_call_one(): void
    {
        $election = $this->newElection();
        $this->close($election);

        $this->actingAs($this->admin)->get($this->url("/buildings/{$this->building->id}/details"))->assertJsonPath('registry.election.id', $election->id)->assertJsonPath('registry.election.date', '10.03.2027')
            ->assertJsonPath('registry.deadline', '10.04.2027');

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->get($this->url("/buildings/{$this->building->id}/details"))->assertOk()->assertJsonPath('registry.can_assemblies', false);
    }
}
