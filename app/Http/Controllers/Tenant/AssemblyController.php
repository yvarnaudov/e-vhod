<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Assemblies\AssemblyService;
use App\Domain\Assemblies\RestDays;
use App\Domain\Assemblies\TallyResult;
use App\Enums\AssemblyStatus;
use App\Enums\AssemblyTemplate;
use App\Enums\AssemblyType;
use App\Enums\DecisionType;
use App\Enums\DeclarationForm;
use App\Enums\ProxyCertification;
use App\Enums\ProxyForm;
use App\Enums\ProxyKind;
use App\Enums\VoteChoice;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssemblyRequest;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Document;
use App\Models\FeeSchedule;
use App\Models\Person;
use App\Models\Unit;
use App\Models\Vote;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class AssemblyController extends Controller
{
    public function __construct(private AssemblyService $assemblies) {}

    public function index(Request $request): Response
    {
        Gate::authorize('assemblies.view');

        $list = Assembly::query()->with('building:id,name')
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('scheduled_at')->paginate(25)->withQueryString();

        return Inertia::render('Tenant/Assemblies/Index', [
            'assemblies' => $list->through(fn (Assembly $a) => [
                'id' => $a->id, 'building' => $a->building->name, 'type_label' => $a->type->label(), 'status' => $a->status->value,
                'status_label' => $a->status->label(), 'scheduled_at' => $a->scheduled_at->format('Y-m-d H:i'), 'location' => $a->location,
                'is_repeat' => $a->isRepeat(), 'quorum_reached' => $a->quorum_reached, 'quorum_pct' => $a->quorum_reached_pct,
            ]),
            'filters' => $request->only(['status']),
            'statuses' => collect(AssemblyStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'can' => ['manage' => $request->user()->can('assemblies.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('assemblies.manage');

        return Inertia::render('Tenant/Assemblies/Form', ['assembly' => null, ...$this->formOptions(), 'defaults' => $request->only('building', 'template')]);
    }

    public function store(AssemblyRequest $request): RedirectResponse
    {
        $assembly = $this->assemblies->create($request->validated(), $request->user());

        return redirect()->route('tenant.assemblies.show', ['assembly' => $assembly->id])->with('success', __('assemblies.created'));
    }

    public function edit(Assembly $assembly): Response
    {
        Gate::authorize('assemblies.manage');
        abort_unless($assembly->isEditable(), 403);

        return Inertia::render('Tenant/Assemblies/Form', [
            'assembly' => [...$assembly->only(['id', 'building_id', 'called_by_person_id', 'location', 'meeting_url', 'meeting_note', 'agenda_notes']), 'type' => $assembly->type->value, 'scheduled_at' => $assembly->scheduled_at->format('Y-m-d\TH:i')],
            ...$this->formOptions(),
            'defaults' => [],
        ]);
    }

    public function update(AssemblyRequest $request, Assembly $assembly): RedirectResponse
    {
        abort_unless($assembly->isEditable(), 403);

        // The agenda a meeting started from is chosen when it is made, not afterwards.
        $assembly->update(collect($request->validated())->except('template')->all());

        return redirect()->route('tenant.assemblies.show', ['assembly' => $assembly->id])->with('success', __('assemblies.updated'));
    }

    public function destroy(Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');
        abort_unless($assembly->status === AssemblyStatus::Draft, 403);

        $assembly->delete();

        return redirect()->route('tenant.assemblies.index')->with('success', __('assemblies.deleted'));
    }

    public function show(Request $request, Assembly $assembly): Response
    {
        Gate::authorize('assemblies.view');

        $assembly->load(['building:id,name,board_email', 'calledBy:id,name', 'dominantOwner:id,name', 'items', 'repeatSession:id,parent_assembly_id', 'parent:id']);
        $live = in_array($assembly->status, [AssemblyStatus::Held, AssemblyStatus::Closed], true);
        $attendance = $assembly->attendances()->with('verifier:id,name')->get()->keyBy('unit_id');
        $votes = Vote::whereIn('agenda_item_id', $assembly->items->pluck('id'))->get()->groupBy('agenda_item_id');
        $quorum = $this->assemblies->quorum($assembly);

        return Inertia::render('Tenant/Assemblies/Show', [
            'assembly' => [
                'id' => $assembly->id,
                'building_id' => $assembly->building_id,
                'building' => $assembly->building->name,
                'board_email_missing' => blank($assembly->building->board_email),
                'type_label' => $assembly->type->label(),
                'status' => $assembly->status->value,
                'status_label' => $assembly->status->label(),
                'scheduled_at' => $assembly->scheduled_at->format('Y-m-d H:i'),
                'location' => $assembly->location,
                'meeting_url' => $assembly->meeting_url,
                'meeting_note' => $assembly->meeting_note,
                'called_by' => $assembly->calledBy?->name,
                'agenda_notes' => $assembly->agenda_notes,
                'invitation_posted_at' => $assembly->invitation_posted_at?->format('Y-m-d H:i'),
                'urgent_reason' => $assembly->urgent_reason,
                'rest_day' => $assembly->isEditable() ? RestDays::name($assembly->scheduled_at, $this->assemblies->rules()->restDays) : null,
                'invitation_sent_at' => $assembly->invitation_sent_at?->format('Y-m-d H:i'),
                'total_parts' => (float) $assembly->totalIdealParts(),
                'quorum_required_pct' => $assembly->quorum_required_bp / 100,
                'non_attendance_voting' => $assembly->non_attendance_voting,
                'non_attendance_ends_on' => $assembly->non_attendance_ends_on?->toDateString(),
                'non_attendance_window_ends' => $assembly->nonAttendanceWindowEnds()->toDateString(),
                'meeting_ended' => $assembly->meeting_ended_at !== null,
                'accepts_declarations' => $assembly->acceptsDeclarations(),
                'dominant_owner' => $assembly->dominant_owner_person_id ? ['name' => $assembly->dominantOwner?->name, 'pct' => $assembly->dominant_owner_pct] : null,
                'notice_days' => $assembly->notice_days,
                'cancel_reason' => $assembly->cancel_reason,
                'editable' => $assembly->isEditable(),
                'is_repeat' => $assembly->isRepeat(),
                'parent_id' => $assembly->parent_assembly_id,
                'repeat_id' => $assembly->repeatSession?->id,
                'quorum_reached' => $assembly->quorum_reached,
                'closed_at' => $assembly->closed_at?->format('Y-m-d H:i'),
                'protocol_due_on' => in_array($assembly->status, [AssemblyStatus::Held, AssemblyStatus::Closed], true) ? $assembly->protocolDueOn()->toDateString() : null,
                'protocol_notice' => $assembly->protocol_notice_posted_at === null ? null : [
                    'posted_at' => $assembly->protocol_notice_posted_at->format('Y-m-d\TH:i'), 'place' => $assembly->protocol_notice_place, 'witness' => $assembly->protocol_notice_witness,
                    'contest_until' => $assembly->contestUntil()->toDateString(), 'contest_until_absent' => $assembly->contestUntil(true)->toDateString(), 'court_until' => $assembly->courtUntil()->toDateString(),
                    'late' => $assembly->protocol_notice_posted_at->startOfDay()->gt($assembly->protocolDueOn()),
                ],
            ],
            'quorum' => $live ? [
                'present_pct' => round($quorum->percent(), 4), 'required_pct' => $assembly->quorum_required_bp / 100, 'reached' => $quorum->reached,
                'present_units' => $attendance->count(),
            ] : null,
            'items' => $assembly->items->map(function ($item) use ($assembly, $live) {
                $tally = $live && $item->decision_type->isVoted() ? $this->assemblies->tally($assembly, $item) : null;
                $closed = $assembly->status === AssemblyStatus::Closed;

                return [
                    'id' => $item->id,
                    'position' => $item->position,
                    'title' => $item->title,
                    'description' => $item->description,
                    'decision_type' => $item->decision_type->value,
                    'decision_label' => $item->decision_type->label(),
                    'voted' => $item->decision_type->isVoted(),
                    'proposal_text' => $item->proposal_text,
                    'related_fee_schedule_id' => $item->related_fee_schedule_id,
                    'affected_person_id' => $item->affected_person_id,
                    'non_attendance' => $item->non_attendance,
                    'excluded_unit_ids' => $this->assemblies->excludedUnits($assembly, $item)->pluck('id')->values(),
                    'also_by_objects' => $item->also_by_objects,
                    'for_units' => $tally?->forUnits,
                    'total_units' => $tally?->totalUnits,
                    'result' => ! $item->decision_type->isVoted() ? 'informational' : ($closed ? $item->result : $tally?->status),
                    'result_label' => __('enums.agenda_result.'.(! $item->decision_type->isVoted() ? 'informational' : ($closed ? ($item->result ?? 'no_decision') : ($tally?->status ?? 'pending')))),
                    'for_pct' => $closed ? $item->for_pct : $tally?->forPct(),
                    'against_pct' => $closed ? $item->against_pct : $tally?->againstPct(),
                    'abstain_pct' => $closed ? $item->abstain_pct : $tally?->abstainPct(),
                    'pending' => ! $closed && $tally?->status === TallyResult::PENDING,
                ];
            })->values(),
            'units' => ($live || $assembly->status === AssemblyStatus::Invited) ? $this->unitRows($assembly, $attendance) : [],
            'votes' => $live ? $assembly->items->mapWithKeys(fn ($i) => [$i->id => ($votes[$i->id] ?? collect())->mapWithKeys(fn (Vote $v) => [$v->unit_id => $v->choice->value])]) : (object) [],
            'notice' => [
                'ok' => $assembly->invitation_posted_at ? $this->assemblies->noticeIsLongEnough(CarbonImmutable::parse($assembly->invitation_posted_at), $assembly) : null,
                'days' => $assembly->notice_days,
            ],
            'decision_types' => collect(DecisionType::offered($assembly->items->contains(fn ($i) => $i->decision_type === DecisionType::TwoThirdsOfAll)))->map(fn ($d) => ['value' => $d->value, 'label' => $d->label()])->values(),
            'declarations' => $assembly->declarations()->with('unit.type:id,name', 'unit.entrance:id,name', 'votes')->get()->map(fn ($d) => [
                'id' => $d->id, 'unit_id' => $d->unit_id, 'unit' => $d->unit->label(), 'signer_name' => $d->signer_name, 'form' => $d->form->value, 'form_label' => $d->form->label(),
                'document_ref' => $d->document_ref, 'received_on' => $d->received_on->toDateString(), 'ideal_parts' => $d->unit->ideal_parts,
                'choices' => $d->votes->mapWithKeys(fn ($v) => [$v->agenda_item_id => $v->choice->value]),
            ])->values(),
            'declaration_forms' => collect(DeclarationForm::cases())->map(fn ($f) => ['value' => $f->value, 'label' => $f->label()])->values(),
            'proxy_options' => [
                'kinds' => collect(ProxyKind::cases())->map(fn ($k) => ['value' => $k->value, 'label' => $k->label()])->values(),
                'forms' => collect(ProxyForm::cases())->map(fn ($f) => ['value' => $f->value, 'label' => $f->label()])->values(),
                'certifications' => collect(ProxyCertification::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()])->values(),
            ],
            'choices' => collect(VoteChoice::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()]),
            'documents' => Document::attachedTo('assembly', $assembly->id)->latest()->get()->map(fn ($d) => [
                'id' => $d->id, 'name' => $d->name, 'category_label' => $d->category->label(), 'size' => $d->sizeLabel(), 'created_at' => $d->created_at->format('d.m.Y'),
            ])->values(),
            'can_documents' => ['view' => $request->user()->can('documents.view'), 'manage' => $request->user()->can('documents.manage')],
            'schedules' => FeeSchedule::where('building_id', $assembly->building_id)->orderBy('name')->get(['id', 'name']),
            'persons' => Person::orderBy('name')->get(['id', 'name']),
            'today' => now()->toDateString(),
            'can' => [
                'manage' => $request->user()->can('assemblies.manage'),
                'vote' => $request->user()->can('votes.record') || $request->user()->can('assemblies.manage'),
            ],
        ]);
    }

    public function invite(Request $request, Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');

        $data = $request->validate([
            'posted_at' => ['required', 'date', fn ($a, $v, $fail) => ! self::notInTheFuture($v) && $fail(__('assemblies.errors.future'))],
            'urgent_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->assemblies->invite($assembly, CarbonImmutable::parse($data['posted_at']), $data['urgent_reason'] ?? null);

        return back()->with('success', __('assemblies.invited'));
    }

    /** The date and hour a person types are local (Europe/Sofia), whatever the server's clock says. */
    public static function notInTheFuture(string $localDateTime): bool
    {
        return ! CarbonImmutable::parse($localDateTime, 'Europe/Sofia')->gt(CarbonImmutable::now('Europe/Sofia'));
    }

    public function sendInvitations(Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');

        $count = $this->assemblies->sendInvitations($assembly);

        return back()->with('success', __('assemblies.emails_sent', ['count' => $count]));
    }

    public function start(Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');

        $this->assemblies->start($assembly);

        return back()->with('success', __('assemblies.started'));
    }

    public function close(Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');

        $this->assemblies->close($assembly);

        return back()->with('success', __('assemblies.closed'));
    }

    /** Records that the notice «the protocol is ready» was posted at the entrance, when and where, and who witnessed it (чл. 16, ал. 7). */
    public function protocolNotice(Request $request, Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');
        abort_unless($assembly->status === AssemblyStatus::Closed, 404);

        $data = $request->validate([
            'posted_at' => ['required', 'date', 'after_or_equal:'.$assembly->scheduled_at->toDateString(), fn ($a, $v, $fail) => ! self::notInTheFuture($v) && $fail(__('assemblies.errors.future'))],
            'place' => ['required', 'string', 'max:255'],
            'witness' => ['required', 'string', 'max:255'],
        ]);

        $assembly->update(['protocol_notice_posted_at' => $data['posted_at'], 'protocol_notice_place' => $data['place'], 'protocol_notice_witness' => $data['witness']]);

        return back()->with('success', __('assemblies.protocol_notice_saved'));
    }

    public function cancel(Request $request, Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');

        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->assemblies->cancel($assembly, $data['reason']);

        return back()->with('success', __('assemblies.cancelled'));
    }

    public function repeat(Request $request, Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');

        $repeat = $this->assemblies->createRepeatSession($assembly, $request->user());

        return redirect()->route('tenant.assemblies.show', ['assembly' => $repeat->id])->with('success', __('assemblies.repeat_created'));
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'persons' => Person::orderBy('name')->get(['id', 'name']),
            'types' => collect(AssemblyType::cases())->map(fn ($t) => ['value' => $t->value, 'label' => $t->label()]),
            'templates' => collect(AssemblyTemplate::cases())->map(fn ($t) => ['value' => $t->value, 'label' => $t->label()]),
        ];
    }

    /** One row per unit of the building: owners, weight and attendance. */
    private function unitRows(Assembly $assembly, $attendance)
    {
        return Unit::where('building_id', $assembly->building_id)->with(['type:id,name', 'entrance:id,name', 'ownerships.person:id,name'])
            ->orderBy('entrance_id')->orderByRaw('CAST(number AS UNSIGNED)')->orderBy('number')->get()
            ->map(function (Unit $u) use ($attendance) {
                $a = $attendance[$u->id] ?? null;

                return [
                    'id' => $u->id,
                    'label' => $u->label(),
                    'owners' => $u->ownerships->filter->isActive()->map(fn ($o) => ['id' => $o->person->id, 'name' => $o->person->name])->unique('id')->values(),
                    'co_owned' => $u->isCoOwned(),
                    'ideal_parts' => $a ? $a->ideal_parts_snapshot : $u->ideal_parts,
                    'present' => $a !== null,
                    'attendee_person_id' => $a?->attendee_person_id,
                    'proxy_name' => $a?->proxy_name,
                    'proxy_kind' => $a?->proxy_kind?->value,
                    'proxy_form' => $a?->proxy_form?->value,
                    'proxy_certification' => $a?->proxy_certification?->value,
                    'proxy_document' => $a?->proxy_document,
                    'via' => $a?->recorded_via,
                    'arrived_at' => $a?->arrived_at?->format('Y-m-d H:i'),
                    'attendee_name' => $a?->attendee_person_id ? $u->ownerships->firstWhere('person_id', $a->attendee_person_id)?->person?->name : null,
                    'identity_verified' => $a?->identity_verified_at !== null,
                    'identity_verified_at' => $a?->identity_verified_at?->format('Y-m-d H:i'),
                    'identity_verified_by' => $a?->verifier?->name,
                    'identity_note' => $a?->identity_note,
                ];
            })->values();
    }
}
