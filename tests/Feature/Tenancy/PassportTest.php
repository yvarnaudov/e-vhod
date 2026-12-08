<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Compliance\DutyReminders;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Fund;
use App\Models\PassportMeasure;
use App\Models\TechnicalPassport;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\DutyReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** ЗУЕС чл. 52–53: the technical passport, its measures and the decision of the assembly on them (within 3 months of the issue). */
class PassportTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15 09:00');
        config(['buildings.passport' => true]); // hidden in the app for now; these tests cover it as it works when shown

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, fn () => $this->building = Building::factory()->create());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function passport(array $o = [])
    {
        return $this->actingAs($this->admin)->put($this->url("/passport/{$this->building->id}"), [...['issued_on' => '2026-05-01', 'issued_by' => 'Ателие Строй ЕООД', 'number' => 'ТП-17/2026'], ...$o]);
    }

    private function measure(array $o = [])
    {
        return $this->actingAs($this->admin)->post($this->url("/passport/{$this->building->id}/measures"), [...['description' => 'Ремонт на покрива', 'status' => 'open'], ...$o]);
    }

    private function row(string $description = 'Ремонт на покрива'): PassportMeasure
    {
        return $this->inTenant($this->tenant, fn () => PassportMeasure::where('description', $description)->firstOrFail());
    }

    public function test_while_hidden_it_is_not_in_the_menu_its_pages_are_not_found_it_reminds_of_nothing_and_its_document_category_is_not_offered(): void
    {
        $this->passport(['issued_on' => '2026-03-20']); // a decision due on 20.06.2026, and an open measure
        $this->measure(['deadline' => '2026-07-01']);
        $this->assertNotEmpty($this->due());

        config(['buildings.passport' => false]);
        $this->assertSame([], $this->due());
        $this->actingAs($this->admin)->get($this->url('/passport'))->assertNotFound();
        $this->actingAs($this->admin)->get($this->url("/passport/{$this->building->id}"))->assertNotFound();
        $this->actingAs($this->admin)->put($this->url("/passport/{$this->building->id}"), ['issued_on' => '2026-05-01'])->assertNotFound();
        $this->actingAs($this->admin)->get($this->url('/documents/create'))->assertInertia(fn (Assert $p) => $p
            ->where('features.passport', false)
            ->where('categories', fn ($c) => ! collect($c)->contains('value', 'technical_passport')));
    }

    public function test_the_menu_goes_to_the_passport_of_the_building_in_use(): void
    {
        $this->actingAs($this->admin)->get($this->url('/passport'))->assertRedirect($this->url("/passport/{$this->building->id}"));
    }

    public function test_the_passport_is_saved_and_shown_with_the_date_the_assembly_must_decide_by(): void
    {
        $this->passport()->assertSessionHasNoErrors();
        $this->measure()->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url("/passport/{$this->building->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('passport.issued_by', 'Ателие Строй ЕООД')->where('passport.number', 'ТП-17/2026')->where('passport.issued_on', '2026-05-01')
            ->where('passport.decision_due', '2026-08-01')->where('passport.decision_state', 'due')->has('measures', 1));

        $this->passport(['decision_ref' => 'ОС от 12.06.2026, т. 5'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get($this->url("/passport/{$this->building->id}"))->assertInertia(fn (Assert $p) => $p->where('passport.decision_state', null));
    }

    public function test_an_overdue_decision_is_called_out_and_a_passport_without_measures_needs_none(): void
    {
        $this->passport(['issued_on' => '2026-01-10']);
        $this->actingAs($this->admin)->get($this->url("/passport/{$this->building->id}"))->assertInertia(fn (Assert $p) => $p->where('passport.decision_state', null));

        $this->measure();
        $this->actingAs($this->admin)->get($this->url("/passport/{$this->building->id}"))->assertInertia(fn (Assert $p) => $p->where('passport.decision_state', 'overdue'));
    }

    public function test_measures_are_added_changed_finished_and_removed(): void
    {
        $this->measure(['deadline' => '2026-09-30', 'cost' => 'много скъпо'])->assertSessionHasErrors('cost');
        $this->measure(['deadline' => '2026-09-30', 'cost' => '4500.00'])->assertSessionHasNoErrors();

        $m = $this->row();
        $this->assertSame([450000, '2026-09-30', 'open', null], [$m->estimated_cost_minor, $m->deadline->toDateString(), $m->status, $m->done_on]);

        $this->actingAs($this->admin)->put($this->url("/passport-measures/{$m->id}"), ['description' => 'Ремонт на покрива', 'deadline' => '2026-10-31', 'cost' => '5000', 'status' => 'done'])->assertSessionHasNoErrors();
        $m = $this->row();
        $this->assertSame(['done', '2026-06-15', '2026-10-31'], [$m->status, $m->done_on->toDateString(), $m->deadline->toDateString()], 'a finished measure gets a date');

        $this->actingAs($this->admin)->put($this->url("/passport-measures/{$m->id}"), ['description' => 'Ремонт на покрива', 'status' => 'open'])->assertSessionHasNoErrors();
        $this->assertNull($this->row()->done_on, 'reopened: no finish date');

        $this->actingAs($this->admin)->delete($this->url("/passport-measures/{$m->id}"))->assertRedirect();
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => PassportMeasure::count()));
    }

    public function test_a_measure_can_be_tied_to_an_expense_of_the_same_building_only(): void
    {
        $expense = $this->inTenant($this->tenant, fn () => Expense::create([
            'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'repair')->value('id'), 'category_id' => ExpenseCategory::firstOrFail()->id,
            'amount_minor' => 450000, 'currency' => 'EUR', 'incurred_on' => '2026-06-01', 'status' => 'approved', 'decision_ref' => 'ОС, т. 5',
        ]));
        $this->measure(['expense_id' => $expense->id, 'status' => 'done'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url("/passport/{$this->building->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('measures.0.expense_id', $expense->id)->where('measures.0.expense', fn ($v) => str_contains($v, '4500.00') || str_contains($v, '4 500,00') || str_contains($v, '4500')));

        $other = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $foreign = $this->inTenant($this->tenant, fn () => Expense::create([
            'building_id' => $other->id, 'fund_id' => Fund::where('building_id', $other->id)->where('kind', 'repair')->value('id'), 'category_id' => ExpenseCategory::firstOrFail()->id,
            'amount_minor' => 1000, 'currency' => 'EUR', 'incurred_on' => '2026-06-01', 'status' => 'approved',
        ]));
        $this->measure(['description' => 'Друга мярка', 'expense_id' => $foreign->id])->assertStatus(422);
    }

    public function test_the_open_cost_is_shown_next_to_what_the_repair_fund_holds(): void
    {
        $this->measure(['description' => 'А', 'cost' => '1000'])->assertSessionHasNoErrors();
        $this->measure(['description' => 'Б', 'cost' => '250.50'])->assertSessionHasNoErrors();
        $this->measure(['description' => 'В'])->assertSessionHasNoErrors();
        $this->measure(['description' => 'Г', 'cost' => '999', 'status' => 'done'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url("/passport/{$this->building->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('open_cost', '1250.50')->where('open_cost_unknown', 1)->where('repair_fund.balance', '0.00'));
    }

    public function test_the_file_is_a_document_of_its_own_category_attached_to_the_passport(): void
    {
        $this->passport();
        $passport = $this->inTenant($this->tenant, fn () => TechnicalPassport::firstOrFail());

        $this->actingAs($this->admin)->get($this->url("/documents/create?target_type=passport&target_id={$passport->id}"))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('defaults.target.type', 'passport')->where('defaults.target.url', fn ($u) => str_ends_with((string) $u, "/passport/{$this->building->id}")));

        $this->inTenant($this->tenant, fn () => Document::create([
            'building_id' => $this->building->id, 'documentable_type' => 'passport', 'documentable_id' => $passport->id, 'name' => 'Технически паспорт', 'category' => 'technical_passport',
            'visibility' => 'staff', 'path' => 'x', 'original_name' => 'tp.pdf', 'mime' => 'application/pdf', 'size' => 2048,
        ]));
        $this->actingAs($this->admin)->get($this->url("/passport/{$this->building->id}"))->assertInertia(fn (Assert $p) => $p->has('documents', 1)->where('documents.0.name', 'Технически паспорт'));
    }

    public function test_only_those_who_manage_buildings_change_it_and_other_organizations_cannot_reach_it(): void
    {
        $viewer = $this->addMember($this->tenant, SystemRole::Owner);
        $this->actingAs($viewer)->put($this->url("/passport/{$this->building->id}"), ['issued_on' => '2026-05-01'])->assertForbidden();

        $this->measure();
        $m = $this->row();
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/passport/{$this->building->id}")->assertNotFound();
        $this->actingAs($otherAdmin)->put("/app/t/{$other->slug}/passport-measures/{$m->id}", ['description' => 'x', 'status' => 'open'])->assertNotFound();
        $this->actingAs($otherAdmin)->delete("/app/t/{$other->slug}/passport-measures/{$m->id}")->assertNotFound();
    }

    // ---- reminders ---------------------------------------------------------------------------------------------

    private function due(): array
    {
        return $this->inTenant($this->tenant, fn () => collect(DutyReminders::due())->where('kind', DutyReminders::PASSPORT)->values()->all());
    }

    public function test_the_decision_is_reminded_in_the_last_30_days_of_its_three_months_and_after(): void
    {
        $this->passport(['issued_on' => '2026-03-20']);   // the decision is due on 20.06.2026
        $this->measure();

        $this->assertSame('passport_decision', $this->due()[0]['key']);

        $this->passport(['issued_on' => '2026-05-01']);   // due 01.08: 47 days away
        $this->assertSame([], $this->due());

        $this->passport(['issued_on' => '2026-02-01']);   // due 01.05: it passed
        $this->assertSame('passport_decision_overdue', $this->due()[0]['key']);

        $this->passport(['issued_on' => '2026-02-01', 'decision_ref' => 'ОС от 03.04.2026, т. 2']);
        $this->assertSame([], $this->due(), 'decided');
    }

    public function test_a_measure_is_reminded_a_month_before_its_deadline_until_it_is_done(): void
    {
        $this->passport(['issued_on' => '2026-05-01', 'decision_ref' => 'ОС, т. 5']);
        $this->measure(['deadline' => '2026-07-10']);
        $this->measure(['description' => 'Далечна', 'deadline' => '2026-12-31']);
        $this->measure(['description' => 'Без срок']);

        $due = $this->due();
        $this->assertCount(1, $due);
        $this->assertSame('passport_measure', $due[0]['key']);

        $m = $this->row();
        $this->actingAs($this->admin)->put($this->url("/passport-measures/{$m->id}"), ['description' => $m->description, 'deadline' => '2026-05-01', 'status' => 'open']);
        $this->assertSame('passport_measure_overdue', $this->due()[0]['key']);

        $this->actingAs($this->admin)->put($this->url("/passport-measures/{$m->id}"), ['description' => $m->description, 'deadline' => '2026-05-01', 'status' => 'done']);
        $this->assertSame([], $this->due(), 'a finished measure is not reminded about');
    }

    public function test_it_is_reminded_once_per_date_and_the_message_leads_to_the_passport(): void
    {
        Notification::fake();
        $this->passport(['issued_on' => '2026-03-20']);
        $this->measure(['deadline' => '2026-07-10']);

        $this->assertSame(2, $this->inTenant($this->tenant, fn () => app(DutyReminders::class)->run()));
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => app(DutyReminders::class)->run()));

        Notification::assertSentToTimes($this->admin, DutyReminderNotification::class, 2);
        $m = $this->row();
        $this->actingAs($this->admin)->put($this->url("/passport-measures/{$m->id}"), ['description' => $m->description, 'deadline' => '2026-07-12', 'status' => 'open']);
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => app(DutyReminders::class)->run()), 'a new deadline is a new reminder');

        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('stats.duties', fn ($d) => collect($d)->contains(fn ($x) => str_ends_with((string) $x['href'], "/passport/{$this->building->id}"))));
    }
}
