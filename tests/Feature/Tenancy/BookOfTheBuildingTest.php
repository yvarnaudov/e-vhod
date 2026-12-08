<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Fees\ChargeGenerator;
use App\Domain\Privacy\PrivacyService;
use App\Domain\Reports\Report;
use App\Domain\Reports\ReportService;
use App\Enums\SystemRole;
use App\Models\Animal;
use App\Models\Building;
use App\Models\Charge;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\UnitAbsence;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** ЗУЕС чл. 7: what the book of the етажна собственост holds — animals, the time a unit is not used, the declaration, addresses. */
class BookOfTheBuildingTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '1', 'ideal_parts' => 100]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function animal(array $o = []): Animal
    {
        return $this->inTenant($this->tenant, fn () => Animal::create(['unit_id' => $this->unit->id, 'species' => 'dog', 'name' => 'Рекс', 'vet_passport_number' => 'BG-123', ...$o]));
    }

    private function heads(string $period = '2026-03'): int
    {
        $schedule = $this->inTenant($this->tenant, fn () => FeeSchedule::create([
            'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->value('id'),
            'name' => 'Поддръжка', 'kind' => 'maintenance', 'calc_method' => 'fixed_per_resident', 'amount_minor' => 100, 'frequency' => 'monthly',
            'starts_on' => '2026-01-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => true,
        ]));
        $this->inTenant($this->tenant, fn () => app(ChargeGenerator::class)->generate($schedule, $period));

        return $this->inTenant($this->tenant, fn () => (int) Charge::where('period', $period)->value('amount_minor'));
    }

    // ---- animals ----------------------------------------------------------------------------------------------

    public function test_a_dog_needs_a_passport_number_but_a_cat_does_not(): void
    {
        $this->actingAs($this->admin)->post($this->url("/units/{$this->unit->id}/animals"), ['species' => 'dog', 'name' => 'Рекс'])->assertSessionHasErrors('vet_passport_number');
        $this->actingAs($this->admin)->post($this->url("/units/{$this->unit->id}/animals"), ['species' => 'dog', 'name' => 'Рекс', 'vet_passport_number' => 'BG-123'])->assertRedirect();
        $this->actingAs($this->admin)->post($this->url("/units/{$this->unit->id}/animals"), ['species' => 'cat', 'name' => 'Мина'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url("/units/{$this->unit->id}/animals"), ['species' => 'dragon'])->assertSessionHasErrors('species');

        $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}"))->assertInertia(fn (Assert $p) => $p
            ->has('animals', 2)->where('animals.0.vet_passport_number', 'BG-123')->where('animals.0.taken_out', true));
    }

    public function test_an_animal_that_is_taken_out_counts_as_one_person_in_the_fee(): void
    {
        $this->assertSame(100, $this->heads(), 'nobody lives there: one person');
    }

    public function test_each_animal_adds_one_person_and_the_business_multiple_applies_on_top(): void
    {
        $this->animal();
        $this->animal(['species' => 'cat', 'name' => 'Мина', 'vet_passport_number' => null]);
        $this->assertSame(300, $this->heads(), 'one (empty unit) + two animals');

        $this->inTenant($this->tenant, fn () => $this->unit->update(['fee_multiplier' => 3, 'fee_multiplier_note' => 'ОС, т. 5']));
        $this->assertSame(900, $this->heads('2026-04'), '(one + two animals) × 3');
    }

    public function test_an_animal_that_stays_in_does_not_count_and_dates_bound_it(): void
    {
        $this->animal(['taken_out' => false]);
        $this->animal(['name' => 'Стар', 'registered_on' => '2025-01-01', 'removed_on' => '2026-02-15']);
        $this->animal(['name' => 'Нов', 'registered_on' => '2026-04-01']);

        $this->assertSame(100, $this->heads('2026-03'), 'one gone before March, one not yet there');
    }

    public function test_an_animal_is_counted_for_the_whole_month_it_arrives_in(): void
    {
        $this->animal(['registered_on' => '2026-03-20']);

        $this->assertSame(200, $this->heads('2026-03'));
    }

    public function test_animals_can_be_removed_but_not_across_organizations(): void
    {
        $animal = $this->animal();
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->delete("/app/t/{$other->slug}/animals/{$animal->id}")->assertNotFound();

        $this->actingAs($this->admin)->delete($this->url("/animals/{$animal->id}"))->assertRedirect();
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Animal::count()));
    }

    // ---- time the unit is not used, address, declaration -------------------------------------------------------

    public function test_absences_are_added_validated_and_removed(): void
    {
        $this->actingAs($this->admin)->post($this->url("/units/{$this->unit->id}/absences"), ['from_on' => '2026-06-10', 'to_on' => '2026-06-01'])->assertSessionHasErrors('to_on');
        $this->actingAs($this->admin)->post($this->url("/units/{$this->unit->id}/absences"), ['from_on' => '2026-06-01', 'to_on' => '2026-08-31', 'note' => 'Лято в чужбина'])->assertRedirect();

        $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}"))->assertInertia(fn (Assert $p) => $p->has('absences', 1)->where('absences.0.note', 'Лято в чужбина'));

        $absence = $this->inTenant($this->tenant, fn () => UnitAbsence::firstOrFail());
        $this->actingAs($this->admin)->delete($this->url("/absences/{$absence->id}"))->assertRedirect();
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => UnitAbsence::count()));
    }

    public function test_a_person_has_an_address_that_is_exported_and_erased(): void
    {
        $this->actingAs($this->admin)->post($this->url('/persons'), ['name' => 'Иван Петров Георгиев', 'email' => 'i@example.com', 'address' => 'Варна, ул. Роза 4'])->assertRedirect();
        $person = $this->inTenant($this->tenant, fn () => Person::firstOrFail());
        $this->assertSame('Варна, ул. Роза 4', $person->address);

        $this->actingAs($this->admin)->get($this->url("/persons/{$person->id}/edit"))->assertInertia(fn (Assert $p) => $p->where('person.address', 'Варна, ул. Роза 4'));

        $export = $this->inTenant($this->tenant, fn () => app(PrivacyService::class)->export($person));
        $this->assertSame('Варна, ул. Роза 4', $export['person']['address']);

        $this->inTenant($this->tenant, fn () => app(PrivacyService::class)->anonymise($person));
        $this->assertNull($person->fresh()->address);
    }

    public function test_the_declaration_is_recorded_not_in_the_future_and_can_be_downloaded(): void
    {
        $this->actingAs($this->admin)->put($this->url("/units/{$this->unit->id}/declaration"), ['filed_on' => today()->addDay()->toDateString()])->assertSessionHasErrors('filed_on');
        $this->actingAs($this->admin)->put($this->url("/units/{$this->unit->id}/declaration"), ['filed_on' => '2026-03-02'])->assertRedirect();
        $this->assertSame('2026-03-02', $this->inTenant($this->tenant, fn () => $this->unit->fresh()->declaration_filed_on->toDateString()));
        $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}"))->assertInertia(fn (Assert $p) => $p->where('declaration_filed_on', '2026-03-02'));

        $this->actingAs($this->admin)->put($this->url("/units/{$this->unit->id}/declaration"), ['filed_on' => ''])->assertRedirect();
        $this->assertNull($this->inTenant($this->tenant, fn () => $this->unit->fresh()->declaration_filed_on));

        $pdf = $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}/declaration"))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_the_declaration_and_the_book_are_not_for_other_organizations_or_for_owners(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/units/{$this->unit->id}/declaration")->assertNotFound();
        $this->actingAs($otherAdmin)->put("/app/t/{$other->slug}/units/{$this->unit->id}/declaration", ['filed_on' => '2026-03-02'])->assertNotFound();

        $owner = $this->addMember($this->tenant, SystemRole::Owner);
        $this->actingAs($owner)->get($this->url("/units/{$this->unit->id}/declaration"))->assertForbidden();
        $this->actingAs($owner)->get($this->url("/reports/book?building_id={$this->building->id}"))->assertForbidden();
        $this->actingAs($owner)->get($this->url("/reports/dogs?building_id={$this->building->id}"))->assertForbidden();
        $this->actingAs($owner)->post($this->url("/units/{$this->unit->id}/animals"), ['species' => 'cat'])->assertForbidden();
    }

    // ---- the book and the dog list ----------------------------------------------------------------------------

    public function test_the_book_lists_each_unit_with_what_is_known_and_what_is_missing(): void
    {
        $this->inTenant($this->tenant, function () {
            $owner = Person::factory()->create(['name' => 'Иван Петров Георгиев', 'email' => 'i@example.com']);
            $short = Person::factory()->create(['name' => 'Мария Петрова']);
            $tenant = Person::factory()->create(['name' => 'Асен Николов Колев']);
            Ownership::create(['unit_id' => $this->unit->id, 'person_id' => $owner->id, 'share_numerator' => 1, 'share_denominator' => 1]);
            Occupancy::create(['unit_id' => $this->unit->id, 'person_id' => $short->id, 'kind' => 'family', 'valid_from' => '2025-01-01']);
            Occupancy::create(['unit_id' => $this->unit->id, 'person_id' => $tenant->id, 'kind' => 'tenant', 'valid_from' => '2026-01-10', 'valid_to' => '2026-12-31']);
            UnitAbsence::create(['unit_id' => $this->unit->id, 'from_on' => '2026-06-01', 'to_on' => '2026-08-31']);
        });
        $this->animal();

        $report = $this->inTenant($this->tenant, fn () => app(ReportService::class)->book($this->building));
        $row = $report->sections[0]['rows'][0];

        $this->assertStringContainsString('Иван Петров Георгиев <i@example.com>', $row['owners']);
        $this->assertSame('Мария Петрова', $row['household']);
        $this->assertSame('Асен Николов Колев (10.01.2026 – 31.12.2026)', $row['temporary']);
        $this->assertSame('01.06.2026 – 31.08.2026', $row['absences']);
        $this->assertSame('Куче Рекс №BG-123', $row['animals']);
        $this->assertNull($row['declaration']);
        $this->assertSame('няма декларация; непълно име: Мария Петрова', $row['remarks']);

        $this->inTenant($this->tenant, fn () => $this->unit->update(['declaration_filed_on' => '2026-03-02']));
        $again = $this->inTenant($this->tenant, fn () => app(ReportService::class)->book($this->building))->sections[0]['rows'][0];
        $this->assertSame('02.03.2026', Report::display($again['declaration'], 'date'));
        $this->assertSame('непълно име: Мария Петрова', $again['remarks']);
    }

    public function test_the_book_opens_for_a_unit_with_no_owner_yet_and_for_one_nobody_lives_in(): void
    {
        $this->inTenant($this->tenant, function () {
            // no active owner, but someone who lives there: the case that used to fail with "call to getKey() on string"
            Occupancy::create(['unit_id' => $this->unit->id, 'person_id' => Person::factory()->create(['name' => 'Асен Николов Колев'])->id, 'kind' => 'tenant', 'valid_from' => '2026-01-10']);
            Unit::factory()->create(['building_id' => $this->building->id, 'unit_type_id' => $this->unit->unit_type_id, 'number' => '99']);   // nobody at all
        });

        $rows = $this->inTenant($this->tenant, fn () => app(ReportService::class)->book($this->building))->sections[0]['rows'];

        $this->assertCount(2, $rows);
        $this->assertSame('', $rows[0]['owners']);
        $this->assertStringContainsString('Асен Николов Колев', $rows[0]['temporary']);
        $this->actingAs($this->admin)->get($this->url("/reports/book?building_id={$this->building->id}"))->assertOk();
    }

    public function test_the_dog_list_has_only_dogs_that_are_still_there(): void
    {
        $this->animal();
        $this->animal(['species' => 'cat', 'name' => 'Мина', 'vet_passport_number' => null]);
        $this->animal(['name' => 'Заминал', 'vet_passport_number' => 'BG-9', 'removed_on' => '2025-01-01']);

        $rows = $this->inTenant($this->tenant, fn () => app(ReportService::class)->dogs($this->building))->sections[0]['rows'];

        $this->assertCount(1, $rows);
        $this->assertSame(['name' => 'Рекс', 'passport' => 'BG-123'], array_intersect_key($rows[0], array_flip(['name', 'passport'])));
    }

    public function test_the_book_and_the_dog_list_are_on_the_report_pages_with_a_free_pdf(): void
    {
        $this->assertSame('free', $this->tenant->fresh()->plan->code);

        $this->actingAs($this->admin)->get($this->url('/reports'))->assertInertia(fn (Assert $p) => $p->where('reports', fn ($r) => collect($r)->pluck('type')->contains('book') && collect($r)->pluck('type')->contains('dogs')));

        foreach (['book', 'dogs'] as $type) {
            $this->actingAs($this->admin)->get($this->url("/reports/{$type}?building_id={$this->building->id}"))->assertOk()->assertInertia(fn (Assert $p) => $p->where('pdf_allowed', true));
            $this->actingAs($this->admin)->get($this->url("/reports/{$type}?building_id={$this->building->id}&format=pdf"))->assertOk()->assertHeader('content-type', 'application/pdf');
        }
    }

    public function test_the_unit_page_offers_the_species_and_the_new_fields(): void
    {
        $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}"))->assertInertia(fn (Assert $p) => $p
            ->has('species', 3)->where('declaration_filed_on', null)->has('animals', 0)->has('absences', 0));
    }
}
