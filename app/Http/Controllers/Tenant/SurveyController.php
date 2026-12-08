<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Surveys\SurveyService;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Notifications\SurveyNotification;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Surveys of a building's owners, for the staff: write them as a draft, open them, watch who has answered, read the result, close them. */
class SurveyController extends Controller
{
    public function __construct(private SurveyService $surveys) {}

    public function index(Request $request): Response
    {
        Gate::authorize('surveys.view');

        $list = Survey::query()->with('building:id,name')->withCount('participations')->latest()->paginate(25)->withQueryString();

        return Inertia::render('Tenant/Surveys/Index', [
            'surveys' => $list->through(fn (Survey $s) => $this->present($s) + [
                'answered' => $s->participations_count, 'units' => $s->isDraft() ? null : $this->surveys->eligibleUnits($s)->count(),
            ]),
            'can' => ['manage' => $request->user()->can('surveys.manage')],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('surveys.manage');

        return Inertia::render('Tenant/Surveys/Form', ['survey' => null, ...$this->formOptions()]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('surveys.manage');

        [$data, $questions] = $this->validated($request);

        $survey = DB::transaction(function () use ($request, $data, $questions) {
            $survey = Survey::create($data + ['status' => Survey::DRAFT, 'created_by' => $request->user()->getKey()]);
            $this->saveQuestions($survey, $questions);

            return $survey;
        });

        return redirect()->route('tenant.surveys.show', ['survey' => $survey->id])->with('success', __('surveys.created'));
    }

    public function show(Request $request, Survey $survey): Response
    {
        Gate::authorize('surveys.view');

        $survey->load(['building:id,name', 'author:id,name', 'questions']);
        $participation = $this->surveys->participation($survey);
        $label = fn ($u) => $u->label();

        return Inertia::render('Tenant/Surveys/Show', [
            'survey' => $this->present($survey) + [
                'description' => $survey->description, 'author' => $survey->author?->name, 'published_at' => $survey->published_at?->format('Y-m-d H:i'),
                'questions' => $survey->questions->map(fn (SurveyQuestion $q) => [
                    'id' => $q->id, 'text' => $q->text, 'type' => $q->type, 'type_label' => __("surveys.types.{$q->type}"), 'required' => $q->required,
                    'options' => $q->options ?? [],
                ])->values(),
            ],
            'participation' => [
                'units' => $participation['units'], 'answered' => $participation['answered'],
                'pending' => $participation['pending']->map($label)->values(), 'answered_units' => $participation['answered_units']->map($label)->values(),
            ],
            'results' => $survey->isDraft() ? [] : $this->surveys->results($survey, true),
            'by_unit' => $this->surveys->byUnit($survey),
            'can' => ['manage' => $request->user()->can('surveys.manage')],
        ]);
    }

    public function edit(Survey $survey): Response
    {
        Gate::authorize('surveys.manage');
        abort_unless($survey->isDraft(), 403, __('surveys.errors.only_draft'));

        $survey->load('questions');

        return Inertia::render('Tenant/Surveys/Form', [
            'survey' => [
                ...$survey->only(['id', 'building_id', 'title', 'description', 'anonymous', 'show_results']),
                'closes_at' => $survey->closes_at?->setTimezone(config('app.timezone'))->format('Y-m-d\TH:i'),
                'questions' => $survey->questions->map(fn (SurveyQuestion $q) => [
                    'text' => $q->text, 'type' => $q->type, 'required' => $q->required, 'options' => collect($q->options)->pluck('label')->all(),
                ])->values(),
            ],
            ...$this->formOptions(),
        ]);
    }

    public function update(Request $request, Survey $survey): RedirectResponse
    {
        Gate::authorize('surveys.manage');
        abort_unless($survey->isDraft(), 403, __('surveys.errors.only_draft'));

        [$data, $questions] = $this->validated($request);

        DB::transaction(function () use ($survey, $data, $questions) {
            $survey->update($data);
            $survey->questions()->delete();
            $this->saveQuestions($survey, $questions);
        });

        return redirect()->route('tenant.surveys.show', ['survey' => $survey->id])->with('success', __('surveys.updated'));
    }

    public function destroy(Survey $survey): RedirectResponse
    {
        Gate::authorize('surveys.manage');

        $survey->delete();

        return redirect()->route('tenant.surveys.index')->with('success', __('surveys.deleted'));
    }

    public function publish(Survey $survey): RedirectResponse
    {
        Gate::authorize('surveys.manage');

        $this->surveys->publish($survey);

        return back()->with('success', __('surveys.published'));
    }

    public function close(Survey $survey): RedirectResponse
    {
        Gate::authorize('surveys.manage');

        $this->surveys->close($survey);

        return back()->with('success', __('surveys.closed'));
    }

    /** Asks the owners whose unit has not answered yet to do it, now (it also happens by itself two days before the end). */
    public function remind(Survey $survey): RedirectResponse
    {
        Gate::authorize('surveys.manage');
        abort_unless($survey->isOpen(), 422);

        return back()->with('success', __('surveys.reminded', ['count' => $this->surveys->notify($survey, SurveyNotification::REMINDER)]));
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'anonymous' => ['boolean'],
            'show_results' => ['required', Rule::in([Survey::RESULTS_NEVER, Survey::RESULTS_AFTER_CLOSE, Survey::RESULTS_ALWAYS])],
            'closes_at' => ['nullable', 'date', 'after:now'],
            'questions' => ['required', 'array', 'min:1', 'max:30'],
            'questions.*.text' => ['required', 'string', 'max:500'],
            'questions.*.type' => ['required', Rule::in([SurveyQuestion::SINGLE, SurveyQuestion::MULTIPLE, SurveyQuestion::TEXT])],
            'questions.*.required' => ['boolean'],
            'questions.*.options' => ['nullable', 'array', 'max:20'],
            'questions.*.options.*' => ['nullable', 'string', 'max:200'],
        ], ['questions.required' => __('surveys.errors.no_questions'), 'questions.min' => __('surveys.errors.no_questions')]);

        $questions = collect($data['questions'])->map(function (array $q, int $i) {
            $options = $q['type'] === SurveyQuestion::TEXT ? [] : SurveyService::options($q['options'] ?? []);

            if ($q['type'] !== SurveyQuestion::TEXT && count($options) < 2) {
                throw ValidationException::withMessages(["questions.$i.options" => __('surveys.errors.two_options')]);
            }

            return ['text' => $q['text'], 'type' => $q['type'], 'required' => (bool) ($q['required'] ?? false), 'options' => $options ?: null];
        })->values()->all();

        unset($data['questions']);

        return [$data + ['description' => null, 'closes_at' => null, 'anonymous' => false], $questions];
    }

    /** @param list<array<string, mixed>> $questions */
    private function saveQuestions(Survey $survey, array $questions): void
    {
        foreach ($questions as $i => $q) {
            $survey->questions()->create($q + ['position' => $i + 1]);
        }
    }

    /** @return array<string, mixed> */
    private function present(Survey $s): array
    {
        return [
            'id' => $s->id, 'title' => $s->title, 'building' => $s->building?->name, 'anonymous' => $s->anonymous,
            'state' => $s->state(), 'state_label' => __('surveys.states.'.$s->state()), 'show_results' => $s->show_results,
            'show_results_label' => __('surveys.show_results.'.$s->show_results),
            'closes_at' => $s->closes_at?->setTimezone(config('app.timezone'))->format('Y-m-d H:i'), 'created_at' => $s->created_at->format('Y-m-d H:i'),
            'reminded_at' => $s->reminded_at?->format('Y-m-d H:i'),
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'show_results' => collect([Survey::RESULTS_AFTER_CLOSE, Survey::RESULTS_ALWAYS, Survey::RESULTS_NEVER])->map(fn ($v) => ['value' => $v, 'label' => __("surveys.show_results.$v")])->values(),
        ];
    }
}
