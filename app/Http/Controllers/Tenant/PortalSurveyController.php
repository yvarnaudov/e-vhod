<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Portal\PortalAccess;
use App\Domain\Surveys\SurveyService;
use App\Http\Controllers\Controller;
use App\Models\Survey;
use App\Models\SurveyParticipation;
use App\Models\SurveyQuestion;
use App\Models\Unit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A survey as an OWNER lives it: see the ones of the building where they own a unit, answer once for each of their units (the answer is final),
 * and read the result when the survey lets them. Residents have no say here, as in the assembly.
 */
class PortalSurveyController extends Controller
{
    public function __construct(private SurveyService $surveys) {}

    /** The user's owned units, by building. @return array<string, list<string>> building id => unit ids */
    private function ownedByBuilding(Request $request): array
    {
        return PortalAccess::for($request->user())->units()
            ->filter(fn ($r) => in_array('owner', $r['kinds'], true))
            ->groupBy(fn ($r) => $r['unit']->building_id)->map(fn ($rows) => $rows->map(fn ($r) => $r['unit']->id)->values()->all())->all();
    }

    public function index(Request $request): Response
    {
        $owned = $this->ownedByBuilding($request);

        $list = Survey::whereIn('building_id', array_keys($owned))->where('status', '!=', Survey::DRAFT)->with('building:id,name')
            ->latest('published_at')->paginate(15)->withQueryString();
        $answered = $this->answeredUnits($list->pluck('id')->all(), collect($owned)->flatten()->all());

        return Inertia::render('Tenant/Portal/Surveys', [
            'surveys' => $list->through(function (Survey $s) use ($owned, $answered) {
                $mine = $owned[$s->building_id] ?? [];
                $done = count(array_intersect($mine, $answered[$s->id] ?? []));

                return [
                    'id' => $s->id, 'title' => $s->title, 'building' => $s->building->name, 'state' => $s->state(), 'state_label' => __('surveys.states.'.$s->state()),
                    'closes_at' => $s->closes_at?->setTimezone(config('app.timezone'))->format('Y-m-d H:i'),
                    'todo' => $s->isOpen() ? count($mine) - $done : 0,
                ];
            }),
        ]);
    }

    public function show(Request $request, Survey $survey): Response
    {
        $own = $this->ownFor($request, $survey);

        $survey->load(['building:id,name', 'questions']);
        $units = Unit::with(['type:id,name', 'entrance:id,name'])->whereIn('id', $own)->get()
            ->sortBy(fn ($u) => str_pad($u->number, 6, '0', STR_PAD_LEFT))->values();
        $done = $survey->participations()->whereIn('unit_id', $own)->pluck('unit_id')->all();
        $seeResults = $this->surveys->resultsVisibleToOwners($survey, $done !== []);

        return Inertia::render('Tenant/Portal/Survey', [
            'survey' => [
                'id' => $survey->id, 'title' => $survey->title, 'description' => $survey->description, 'building' => $survey->building->name,
                'anonymous' => $survey->anonymous, 'state' => $survey->state(), 'state_label' => __('surveys.states.'.$survey->state()),
                'closes_at' => $survey->closes_at?->setTimezone(config('app.timezone'))->format('Y-m-d H:i'), 'open' => $survey->isOpen(),
                'questions' => $survey->questions->map(fn (SurveyQuestion $q) => [
                    'id' => $q->id, 'text' => $q->text, 'type' => $q->type, 'required' => $q->required, 'options' => $q->options ?? [],
                ])->values(),
            ],
            'units' => $units->map(fn ($u) => ['id' => $u->id, 'label' => $u->label(), 'answered' => in_array($u->id, $done, true)])->values(),
            // Owners see the shares of each option, never what anybody wrote in their own words.
            'results' => $seeResults ? $this->surveys->results($survey, false) : null,
            'results_note' => $this->resultsNote($survey, $seeResults),
        ]);
    }

    public function submit(Request $request, Survey $survey): RedirectResponse
    {
        $own = $this->ownFor($request, $survey);
        abort_unless($survey->isOpen(), 404);

        $data = $request->validate([
            'unit_ids' => ['required', 'array', 'min:1'], 'unit_ids.*' => ['uuid', Rule::in($own)],
            'answers' => ['nullable', 'array'],
        ], ['unit_ids.required' => __('surveys.errors.pick_unit'), 'unit_ids.min' => __('surveys.errors.pick_unit')]);

        $survey->load('questions');
        $count = $this->surveys->submit($survey, $request->user(), $data['unit_ids'], $data['answers'] ?? []);

        return back()->with('success', __('surveys.thanks', ['count' => $count]));
    }

    /** The user's owned units in the survey's building; 404 for a survey that is a draft or of a building where they own nothing. @return list<string> */
    private function ownFor(Request $request, Survey $survey): array
    {
        abort_if($survey->isDraft(), 404);
        $own = $this->ownedByBuilding($request)[$survey->building_id] ?? [];
        abort_if($own === [], 404);

        return $own;
    }

    /** @param list<string> $surveyIds @param list<string> $units @return array<string, list<string>> survey id => unit ids that answered */
    private function answeredUnits(array $surveyIds, array $units): array
    {
        return SurveyParticipation::whereIn('survey_id', $surveyIds)->whereIn('unit_id', $units)->get(['survey_id', 'unit_id'])
            ->groupBy('survey_id')->map(fn ($rows) => $rows->pluck('unit_id')->all())->all();
    }

    private function resultsNote(Survey $survey, bool $seen): ?string
    {
        if ($seen) {
            return null;
        }

        return match ($survey->show_results) {
            Survey::RESULTS_NEVER => __('surveys.results_note.never'),
            default => __('surveys.results_note.later'),
        };
    }
}
