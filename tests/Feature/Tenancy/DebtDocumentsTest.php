<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Debts\DebtStatementService;
use App\Enums\ChargeStatus;
use App\Enums\OfficerPosition;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Charge;
use App\Models\DebtStatement;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** ЗУЕС чл. 23, ал. 1, т. 12 (the document for the presence or absence of debts) and чл. 38, ал. 2 (the order for execution). */
class DebtDocumentsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Unit $unit;

    private ?FeeSchedule $schedule = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create(['address' => 'ул. Роза 4']);
            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '12']);
            Ownership::create(['unit_id' => $this->unit->id, 'person_id' => Person::factory()->create(['name' => 'Иван Петров Георгиев', 'address' => 'Варна, ул. Роза 4, ап. 12'])->id, 'share_numerator' => 1, 'share_denominator' => 1]);
            BuildingOfficer::create(['building_id' => $this->building->id, 'person_id' => Person::factory()->create(['name' => 'Мария Колева'])->id, 'position' => OfficerPosition::Chairman->value]);
            $this->schedule = FeeSchedule::create([
                'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->value('id'), 'name' => 'Поддръжка',
                'kind' => 'maintenance', 'calc_method' => 'split_by_ideal_parts', 'amount_minor' => 5000, 'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 10,
                'applies_to' => 'all_units', 'active' => false, 'decision_ref' => 'ОС от 15.01.2026, т. 4',
            ]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function charge(string $period, int $minor, string $due, int $paid = 0, bool $withSchedule = true): Charge
    {
        return $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $this->unit->id, 'fee_schedule_id' => $withSchedule ? $this->schedule->id : null, 'period' => $period,
            'description' => "Поддръжка $period", 'amount_minor' => $minor, 'paid_minor' => $paid, 'currency' => 'EUR', 'due_date' => $due,
            'status' => $paid >= $minor ? ChargeStatus::Paid : ($paid > 0 ? ChargeStatus::Partial : ChargeStatus::Open), 'generated_at' => now(),
        ]));
    }

    private function issue(array $o = [])
    {
        return $this->actingAs($this->admin)->post($this->url("/units/{$this->unit->id}/debt-statements"), $o);
    }

    public function test_a_unit_without_debts_gets_a_statement_that_says_so(): void
    {
        $this->charge('2026-01', 5000, '2026-01-10', paid: 5000);

        $this->issue(['requested_by' => 'Нотариус Георгиева'])->assertSessionHasNoErrors()->assertSessionHas('success');

        $s = $this->inTenant($this->tenant, fn () => DebtStatement::firstOrFail());
        $this->assertSame([false, 0, 0, []], [$s->has_debts, $s->outstanding_minor, $s->overdue_minor, $s->lines]);
        $this->assertSame(today()->year.'-0001', $s->number);
        $this->assertSame('Нотариус Георгиева', $s->requested_by);
    }

    public function test_the_statement_lists_what_is_unpaid_and_what_of_it_is_overdue(): void
    {
        $this->charge('2026-01', 5000, '2026-01-10', paid: 2000);                      // 30.00 left, overdue
        $this->charge('2099-01', 4000, '2099-01-10');                                  // 40.00, not yet due
        $this->charge('2026-02', 5000, '2026-02-10', paid: 5000);                      // paid: not listed

        $this->issue()->assertSessionHasNoErrors();

        $s = $this->inTenant($this->tenant, fn () => DebtStatement::firstOrFail());
        $this->assertTrue($s->has_debts);
        $this->assertSame([7000, 3000], [$s->outstanding_minor, $s->overdue_minor]);
        $this->assertSame(['2026-01', '2099-01'], array_column($s->lines, 'period'));
        $this->assertSame([true, false], array_column($s->lines, 'overdue'));
    }

    public function test_it_is_kept_as_issued_even_when_the_debt_is_paid_later(): void
    {
        $charge = $this->charge('2026-01', 5000, '2026-01-10');
        $this->issue()->assertSessionHasNoErrors();

        $this->inTenant($this->tenant, fn () => $charge->update(['paid_minor' => 5000, 'status' => ChargeStatus::Paid]));

        $s = $this->inTenant($this->tenant, fn () => DebtStatement::firstOrFail());
        $this->assertSame(5000, $s->outstanding_minor);
        $html = $this->inTenant($this->tenant, fn () => view('debts.statement', ['statement' => $s->load('unit.building', 'unit.ownerships.person'), 'tenant' => $this->tenant, 'signer' => null])->render());
        $this->assertStringContainsString('има задължения', $html);
        $this->assertStringContainsString('50,00', $html);
        $this->assertStringContainsString('Иван Петров Георгиев', $html);
    }

    public function test_numbers_follow_each_other_per_organization_and_year(): void
    {
        $this->issue();
        $this->issue();

        $numbers = $this->inTenant($this->tenant, fn () => DebtStatement::orderBy('seq')->pluck('number')->all());
        $this->assertSame([today()->year.'-0001', today()->year.'-0002'], $numbers);

        $other = $this->createTenant(User::factory()->create());
        $theirs = $this->inTenant($other, function () {
            $b = Building::factory()->create();
            $u = Unit::factory()->create(['building_id' => $b->id]);

            return app(DebtStatementService::class)->issue($u, null, null);
        });
        $this->assertSame(today()->year.'-0001', $theirs->number, 'another organization has its own sequence');
    }

    public function test_the_statement_downloads_as_a_pdf_and_shows_the_chair_who_signs(): void
    {
        $this->charge('2026-01', 5000, '2026-01-10');
        $this->issue();
        $s = $this->inTenant($this->tenant, fn () => DebtStatement::firstOrFail());

        $pdf = $this->actingAs($this->admin)->get($this->url("/debt-statements/{$s->id}"))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('statement.issued.0.number', $s->number)->where('statement.issued.0.has_debts', true)->where('statement.can_application', true));
    }

    public function test_only_those_who_see_the_charges_issue_it_and_other_organizations_cannot_reach_it(): void
    {
        $owner = $this->addMember($this->tenant, SystemRole::Owner);
        $this->actingAs($owner)->post($this->url("/units/{$this->unit->id}/debt-statements"))->assertForbidden();

        $this->issue();
        $s = $this->inTenant($this->tenant, fn () => DebtStatement::firstOrFail());

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/debt-statements/{$s->id}")->assertNotFound();
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/units/{$this->unit->id}/debt-statements")->assertNotFound();
        $this->actingAs($owner)->get($this->url("/debt-statements/{$s->id}"))->assertForbidden();
    }

    // ---- the application for an order for execution ------------------------------------------------------------

    public function test_the_application_needs_something_overdue(): void
    {
        $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}/execution-application"))->assertNotFound();

        $this->charge('2099-01', 5000, '2099-01-10');   // not yet due
        $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}/execution-application"))->assertNotFound();

        $this->charge('2026-01', 5000, '2026-01-10', paid: 1000);
        $pdf = $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}/execution-application"))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_the_application_names_the_debtor_the_sum_the_decision_and_who_signs(): void
    {
        $this->charge('2026-01', 5000, '2026-01-10', paid: 1000);
        $this->charge('2026-02', 5000, '2026-02-10');
        $this->charge('2099-03', 5000, '2099-03-10');   // not due: not claimed

        $html = $this->inTenant($this->tenant, function () {
            $unit = Unit::with(['building', 'ownerships.person'])->findOrFail($this->unit->id);
            $charges = Charge::where('unit_id', $unit->id)->whereDate('due_date', '<', today())->with('schedule')->orderBy('due_date')->get();

            return view('debts.application', [
                'unit' => $unit, 'charges' => $charges, 'tenant' => $this->tenant, 'signer' => BuildingOfficer::with('person')->first(),
                'owners' => $unit->ownerships->map(fn ($o) => $o->person), 'total' => $charges->sum(fn ($c) => $c->outstandingMinor()),
                'decisions' => $charges->map(fn ($c) => $c->schedule?->decision_ref)->filter()->unique()->values(), 'withoutDecision' => 0,
            ])->render();
        });

        foreach (['ПРОЕКТ', 'Иван Петров Георгиев', 'Варна, ул. Роза 4, ап. 12', '90,00', 'ОС от 15.01.2026, т. 4', 'Мария Колева', 'чл. 410, ал. 1, т. 1', 'чл. 38, ал. 2', 'Препис от решението'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString('2099-03', $html);
        $this->assertStringContainsString('ЗУЕС не урежда лихва за забава', $html);
    }

    public function test_a_charge_without_a_decision_is_called_out_in_the_application(): void
    {
        $this->charge('2026-01', 5000, '2026-01-10', withSchedule: false);

        $unit = $this->inTenant($this->tenant, fn () => Unit::with(['building', 'ownerships.person'])->findOrFail($this->unit->id));
        $html = view('debts.application', [
            'unit' => $unit, 'charges' => $this->inTenant($this->tenant, fn () => Charge::with('schedule')->get()), 'tenant' => $this->tenant, 'signer' => null,
            'owners' => collect(), 'total' => 5000, 'decisions' => collect(), 'withoutDecision' => 1,
        ])->render();

        $this->assertStringContainsString('няма посочено решение на общото събрание', $html);
        $this->assertStringContainsString('Представлява се от председателя', $html);
    }
}
