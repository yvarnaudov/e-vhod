<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Surveys\SurveyService;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyParticipation;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\SurveyNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * «Анкети»: non-binding polls of the owners of one building. One answer per unit, final once given; anonymous or with names;
 * the result for the manager and (as the survey allows) for the owners.
 *
 * Fixture: Блок А has units 12 and 21 (Мария owns both, and has an account), 20 (Георги, no account) and 30 (nobody); Блок Б has unit 5 (Иван, with an account).
 * Петър has an account and lives in 12 (a resident).
 */
class SurveysTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $maria;

    private User $ivan;

    private User $petar;

    private Building $a;

    private Building $b;

    private Unit $u12;

    private Unit $u21;

    private Unit $u20;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);

        $this->maria = User::factory()->create();
        $this->ivan = User::factory()->create();
        $this->petar = User::factory()->create();
        $this->addMember($this->tenant, SystemRole::Owner, $this->maria);
        $this->addMember($this->tenant, SystemRole::Owner, $this->ivan);
        $this->addMember($this->tenant, SystemRole::Resident, $this->petar);

        $this->inTenant($this->tenant, function () {
            $this->a = Building::factory()->create(['name' => 'Блок А']);
            $this->b = Building::factory()->create(['name' => 'Блок Б']);
            $this->u12 = Unit::factory()->create(['building_id' => $this->a->id, 'number' => '12']);
            $this->u21 = Unit::factory()->create(['building_id' => $this->a->id, 'number' => '21']);
            $this->u20 = Unit::factory()->create(['building_id' => $this->a->id, 'number' => '20']);
            Unit::factory()->create(['building_id' => $this->a->id, 'number' => '30']);
            $u5 = Unit::factory()->create(['building_id' => $this->b->id, 'number' => '5']);

            $mariaPerson = Person::factory()->create(['name' => 'Мария Иванова', 'user_id' => $this->maria->id]);
            $georgi = Person::factory()->create(['name' => 'Георги Георгиев', 'user_id' => null]);
            Ownership::create(['unit_id' => $this->u12->id, 'person_id' => $mariaPerson->id]);
            Ownership::create(['unit_id' => $this->u21->id, 'person_id' => $mariaPerson->id]);
            Ownership::create(['unit_id' => $this->u20->id, 'person_id' => $georgi->id]);
            Ownership::create(['unit_id' => $u5->id, 'person_id' => Person::factory()->create(['user_id' => $this->ivan->id])->id]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return $override + [
            'building_id' => $this->a->id, 'title' => 'Ремонт на покрива', 'description' => 'Какво мислите?', 'anonymous' => false, 'show_results' => 'after_close',
            'questions' => [
                ['text' => 'Правим ли ремонта?', 'type' => 'single', 'required' => true, 'options' => ['Да', 'Не']],
                ['text' => 'Кои части?', 'type' => 'multiple', 'required' => false, 'options' => ['Покрив', 'Улуци', 'Комин']],
                ['text' => 'Коментар', 'type' => 'text', 'required' => false],
            ],
        ];
    }

    private function make(array $override = [], bool $publish = true): Survey
    {
        $this->actingAs($this->admin)->post($this->url('/surveys'), $this->payload($override))->assertSessionHasNoErrors()->assertRedirect();
        $survey = $this->inTenant($this->tenant, fn () => Survey::latest('created_at')->latest('id')->firstOrFail());

        if ($publish) {
            $this->actingAs($this->admin)->post($this->url("/surveys/{$survey->id}/publish"))->assertSessionHasNoErrors();
        }

        return $survey->fresh();
    }

    /** The answers an owner would send: option labels become ids. */
    private function answers(Survey $survey, array $picks): array
    {
        return $this->inTenant($this->tenant, function () use ($survey, $picks) {
            $out = [];
            foreach ($survey->questions()->get() as $q) {
                if (! array_key_exists($q->position - 1, $picks)) {
                    continue;
                }
                $pick = $picks[$q->position - 1];
                $byLabel = fn ($label) => collect($q->options)->firstWhere('label', $label)['id'];
                $out[$q->id] = $q->type === 'text' ? $pick : (is_array($pick) ? array_map($byLabel, $pick) : $byLabel($pick));
            }

            return $out;
        });
    }

    private function answer(User $as, Survey $survey, array $units, array $picks)
    {
        return $this->actingAs($as)->post($this->url("/portal/surveys/{$survey->id}"), ['unit_ids' => collect($units)->map->id->all(), 'answers' => $this->answers($survey, $picks)]);
    }

    public function test_a_draft_is_made_edited_and_only_then_opened_to_the_owners(): void
    {
        $survey = $this->make(publish: false);

        $this->assertSame('draft', $survey->status);
        $this->inTenant($this->tenant, function () use ($survey) {
            $this->assertSame(3, $survey->questions()->count());
            $this->assertCount(2, $survey->questions()->first()->options);
        });

        // Nobody but the staff sees a draft.
        $this->actingAs($this->maria)->get($this->url("/portal/surveys/{$survey->id}"))->assertNotFound();
        $this->actingAs($this->maria)->get($this->url('/portal/surveys'))->assertInertia(fn (Assert $p) => $p->has('surveys.data', 0));

        $this->actingAs($this->admin)->put($this->url("/surveys/{$survey->id}"), $this->payload(['title' => 'Нов заглавие']))->assertSessionHasNoErrors();
        $this->assertSame('Нов заглавие', $survey->fresh()->title);

        $this->actingAs($this->admin)->post($this->url("/surveys/{$survey->id}/publish"))->assertSessionHasNoErrors();
        $this->assertSame('open', $survey->fresh()->status);
        Notification::assertSentTo($this->maria, SurveyNotification::class);
        Notification::assertNotSentTo([$this->ivan, $this->petar, $this->admin], SurveyNotification::class);   // not owners of Блок А

        // Once open, the questions are final.
        $this->actingAs($this->admin)->put($this->url("/surveys/{$survey->id}"), $this->payload())->assertForbidden();
        $this->actingAs($this->admin)->get($this->url("/surveys/{$survey->id}/edit"))->assertForbidden();
    }

    public function test_a_survey_needs_questions_with_enough_answers(): void
    {
        $this->actingAs($this->admin)->post($this->url('/surveys'), $this->payload(['questions' => []]))->assertSessionHasErrors('questions');
        $this->actingAs($this->admin)->post($this->url('/surveys'), $this->payload(['questions' => [['text' => 'Само един?', 'type' => 'single', 'required' => true, 'options' => ['Да']]]]))
            ->assertSessionHasErrors('questions.0.options');
        $this->actingAs($this->admin)->post($this->url('/surveys'), $this->payload(['closes_at' => now()->subDay()->format('Y-m-d\TH:i')]))->assertSessionHasErrors('closes_at');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Survey::count()));
    }

    public function test_an_owner_answers_once_for_each_unit_and_the_answer_is_final(): void
    {
        $survey = $this->make();
        $both = $this->inTenant($this->tenant, fn () => [$this->u12, $this->u21]);

        $this->answer($this->maria, $survey, [$this->u12], ['Да', ['Покрив', 'Улуци'], 'Спешно'])->assertSessionHasNoErrors();

        $this->inTenant($this->tenant, function () use ($survey) {
            $this->assertSame(1, SurveyParticipation::where('survey_id', $survey->id)->count());
            $this->assertSame($this->u12->id, SurveyAnswer::first()->unit_id);
        });

        // Again for the same unit: refused. For both units: only the one that has not answered is recorded.
        $this->answer($this->maria, $survey, [$this->u12], ['Не'])->assertSessionHasErrors('unit_ids');
        $this->answer($this->maria, $survey, $both, ['Не'])->assertSessionHasNoErrors();

        $this->inTenant($this->tenant, function () use ($survey) {
            $this->assertSame(2, SurveyParticipation::where('survey_id', $survey->id)->count());
            $this->assertSame(2, SurveyAnswer::count());
        });

        $this->actingAs($this->maria)->get($this->url("/portal/surveys/{$survey->id}"))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('units.0.answered', true)->where('units.1.answered', true));
    }

    public function test_what_is_sent_is_checked_against_the_questions(): void
    {
        $survey = $this->make();
        $q = $this->inTenant($this->tenant, fn () => $survey->questions()->get());
        $units = [$this->u12];

        // The required question is missing.
        $this->actingAs($this->maria)->post($this->url("/portal/surveys/{$survey->id}"), ['unit_ids' => [$this->u12->id], 'answers' => []])->assertSessionHasErrors("answers.{$q[0]->id}");
        // An option that is not one of the question's.
        $this->actingAs($this->maria)->post($this->url("/portal/surveys/{$survey->id}"), ['unit_ids' => [$this->u12->id], 'answers' => [$q[0]->id => 'nonsense']])->assertSessionHasErrors("answers.{$q[0]->id}");
        // Two answers to a one-answer question.
        $two = array_column($q[0]->options, 'id');
        $this->actingAs($this->maria)->post($this->url("/portal/surveys/{$survey->id}"), ['unit_ids' => [$this->u12->id], 'answers' => [$q[0]->id => $two]])->assertSessionHasErrors("answers.{$q[0]->id}");
        // No unit chosen.
        $this->actingAs($this->maria)->post($this->url("/portal/surveys/{$survey->id}"), ['unit_ids' => [], 'answers' => $this->answers($survey, ['Да'])])->assertSessionHasErrors('unit_ids');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => SurveyParticipation::count()));
        $this->assertNotEmpty($units);
    }

    public function test_only_an_owner_of_the_building_may_answer_and_never_for_a_unit_of_somebody_else(): void
    {
        $survey = $this->make();

        // A resident, an owner of another building, and the staff have no unit here.
        $this->answer($this->petar, $survey, [$this->u12], ['Да'])->assertNotFound();
        $this->answer($this->ivan, $survey, [$this->u12], ['Да'])->assertNotFound();
        $this->actingAs($this->ivan)->get($this->url("/portal/surveys/{$survey->id}"))->assertNotFound();
        $this->actingAs($this->petar)->get($this->url("/portal/surveys/{$survey->id}"))->assertNotFound();

        // An owner naming a unit that is not theirs.
        $this->answer($this->maria, $survey, [$this->u20], ['Да'])->assertSessionHasErrors('unit_ids.0');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => SurveyParticipation::count()));
    }

    public function test_an_anonymous_survey_keeps_no_link_between_a_unit_and_its_answer(): void
    {
        $survey = $this->make(['anonymous' => true]);

        $this->answer($this->maria, $survey, [$this->u12, $this->u21], ['Да', ['Покрив'], 'Тайна'])->assertSessionHasNoErrors();

        $this->inTenant($this->tenant, function () use ($survey) {
            $this->assertSame(2, SurveyAnswer::where('survey_id', $survey->id)->whereNull('unit_id')->count());
            $this->assertSame(2, SurveyParticipation::where('survey_id', $survey->id)->whereNull('user_id')->count());   // who answered is not kept either
        });

        // The manager sees that the units took part, but never who said what.
        $this->actingAs($this->admin)->get($this->url("/surveys/{$survey->id}"))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('by_unit', [])->where('participation.answered', 2)->has('participation.answered_units', 2)->has('results', 3));
    }

    public function test_a_named_survey_shows_the_manager_what_each_unit_answered(): void
    {
        $survey = $this->make();
        $this->answer($this->maria, $survey, [$this->u12], ['Да', [], 'Подкрепям'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url("/surveys/{$survey->id}"))->assertInertia(fn (Assert $p) => $p
            ->has('by_unit', 1)->where('by_unit.0.unit', fn ($label) => str_contains($label, '12'))
            ->where('results.2.texts', ['Подкрепям'])->where('participation.units', 3)->where('participation.answered', 1)->has('participation.pending', 2));
    }

    public function test_the_result_counts_options_and_owners_see_it_only_as_the_survey_allows(): void
    {
        $survey = $this->make();   // after_close
        $this->answer($this->maria, $survey, [$this->u12, $this->u21], ['Да', ['Покрив', 'Улуци'], 'Личен коментар'])->assertSessionHasNoErrors();

        $manager = $this->actingAs($this->admin)->get($this->url("/surveys/{$survey->id}"))->viewData('page')['props']['results'];
        $this->assertSame(2, $manager[0]['options'][0]['count']);           // «Да»
        $this->assertSame(100.0, $manager[0]['options'][0]['percent']);
        $this->assertSame(0, $manager[0]['options'][1]['count']);
        $this->assertSame(2, $manager[1]['options'][0]['count']);           // «Покрив»
        $this->assertSame(0, $manager[1]['options'][2]['count']);           // «Комин»

        // Not before it closes.
        $this->actingAs($this->maria)->get($this->url("/portal/surveys/{$survey->id}"))->assertInertia(fn (Assert $p) => $p->where('results', null)->where('results_note', fn ($n) => $n !== null));

        $this->actingAs($this->admin)->post($this->url("/surveys/{$survey->id}/close"))->assertSessionHasNoErrors();

        // After it closes: the shares, but never what anybody wrote.
        $owner = $this->actingAs($this->maria)->get($this->url("/portal/surveys/{$survey->id}"))->viewData('page')['props'];
        $this->assertSame(2, $owner['results'][0]['options'][0]['count']);
        $this->assertNull($owner['results'][2]['texts']);
        $this->answer($this->maria, $survey, [$this->u12], ['Да'])->assertNotFound();   // closed: no more answers
    }

    public function test_the_other_result_settings(): void
    {
        $never = $this->make(['show_results' => 'never']);
        $always = $this->make(['show_results' => 'always']);

        foreach ([$never, $always] as $survey) {
            $this->actingAs($this->maria)->get($this->url("/portal/surveys/{$survey->id}"))->assertInertia(fn (Assert $p) => $p->where('results', null));
            $this->answer($this->maria, $survey, [$this->u12], ['Да'])->assertSessionHasNoErrors();
        }

        // «always»: the owner sees it as soon as they have answered; «never»: not even when it is over.
        $this->actingAs($this->maria)->get($this->url("/portal/surveys/{$always->id}"))->assertInertia(fn (Assert $p) => $p->has('results', 3));
        $this->actingAs($this->admin)->post($this->url("/surveys/{$never->id}/close"));
        $this->actingAs($this->maria)->get($this->url("/portal/surveys/{$never->id}"))->assertInertia(fn (Assert $p) => $p->where('results', null));
    }

    public function test_a_survey_whose_time_has_run_out_is_closed_and_the_hourly_job_writes_it_down(): void
    {
        $survey = $this->make(['closes_at' => now()->addHour()->format('Y-m-d\TH:i')]);

        $this->travel(2)->hours();

        $this->assertSame('closed', $survey->fresh()->state());
        $this->answer($this->maria, $survey, [$this->u12], ['Да'])->assertNotFound();

        $this->inTenant($this->tenant, fn () => app(SurveyService::class)->sendDue());
        $this->assertSame('closed', $survey->fresh()->status);
        $this->assertNotNull($survey->fresh()->closed_at);
    }

    public function test_those_who_have_not_answered_are_reminded_once_before_the_end(): void
    {
        $survey = $this->make(['closes_at' => now()->addDays(10)->format('Y-m-d\TH:i')]);
        Notification::fake();

        // Too early: nothing.
        $this->inTenant($this->tenant, fn () => app(SurveyService::class)->sendDue());
        Notification::assertNothingSent();

        // Maria has answered for one of her two units: the other still has not.
        $this->answer($this->maria, $survey, [$this->u12], ['Да']);
        $this->travel(9)->days();

        $this->inTenant($this->tenant, fn () => app(SurveyService::class)->sendDue());
        Notification::assertSentTo($this->maria, SurveyNotification::class);
        $this->assertNotNull($survey->fresh()->reminded_at);

        // Once only.
        Notification::fake();
        $this->inTenant($this->tenant, fn () => app(SurveyService::class)->sendDue());
        Notification::assertNothingSent();
    }

    public function test_a_reminder_skips_owners_whose_units_have_all_answered(): void
    {
        $survey = $this->make();
        Notification::fake();

        $this->answer($this->maria, $survey, [$this->u12, $this->u21], ['Да']);

        $this->actingAs($this->admin)->post($this->url("/surveys/{$survey->id}/remind"))->assertSessionHasNoErrors();

        Notification::assertNothingSent();   // Георги owns the only unit left and has no account
    }

    public function test_rights_and_other_organizations(): void
    {
        $survey = $this->make();
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);

        // A cashier may read, not write; an owner has no staff pages at all.
        $this->actingAs($cashier)->get($this->url('/surveys'))->assertOk();
        $this->actingAs($cashier)->get($this->url("/surveys/{$survey->id}"))->assertOk();
        $this->actingAs($cashier)->post($this->url('/surveys'), $this->payload())->assertForbidden();
        $this->actingAs($cashier)->post($this->url("/surveys/{$survey->id}/close"))->assertForbidden();
        $this->actingAs($cashier)->delete($this->url("/surveys/{$survey->id}"))->assertForbidden();
        $this->actingAs($this->maria)->get($this->url('/surveys'))->assertForbidden();

        // Another organization neither sees it nor can reach it.
        $other = $this->createTenant($stranger = User::factory()->create());
        $this->actingAs($stranger)->get("/app/t/{$other->slug}/surveys/{$survey->id}")->assertNotFound();
        $this->actingAs($stranger)->get("/app/t/{$other->slug}/surveys")->assertOk()->assertInertia(fn (Assert $p) => $p->has('surveys.data', 0));

        $this->actingAs($this->admin)->delete($this->url("/surveys/{$survey->id}"))->assertRedirect();
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Survey::count()));
    }

    public function test_the_dashboard_counts_the_open_surveys_for_those_who_may_see_them(): void
    {
        $this->make(publish: false);                                                          // a draft
        $open = $this->make();
        $this->make(['closes_at' => now()->addHour()->format('Y-m-d\TH:i')]);
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('stats.open_surveys', 2));

        // One that ran out of time is no longer counted, even before the hourly job writes it down.
        $this->travel(2)->hours();
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('stats.open_surveys', 1));

        $this->actingAs($this->admin)->post($this->url("/surveys/{$open->id}/close"));
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('stats.open_surveys', 0));
    }
}
