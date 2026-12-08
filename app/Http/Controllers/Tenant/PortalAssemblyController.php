<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Assemblies\AssemblyService;
use App\Domain\Portal\PortalAccess;
use App\Enums\AssemblyStatus;
use App\Enums\VoteChoice;
use App\Http\Controllers\Controller;
use App\Models\AgendaItem;
use App\Models\Assembly;
use App\Models\Ownership;
use App\Models\Unit;
use App\Models\Vote;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The general assembly as an OWNER lives it: see the agenda, mark their own units present and vote for them while the meeting is held,
 * and read the result afterwards. Only owners (residents have no voice), only their own units; the organization can switch it off
 * (`portal_assembly` setting, on by default). Attendance and votes written here carry `recorded_via = online` and the manager can correct them.
 */
class PortalAssemblyController extends Controller
{
    public function __construct(private AssemblyService $assemblies, private CurrentTenant $current) {}

    /** The user's own (owned) units in the assembly's building, and the person who owns each for them. @return array<string, ?string> unit id => person id */
    private function ownedUnits(Request $request, Assembly $assembly): array
    {
        $access = PortalAccess::for($request->user());
        $unitIds = $access->units()->filter(fn ($r) => in_array('owner', $r['kinds'], true) && $r['unit']->building_id === $assembly->building_id)->map(fn ($r) => $r['unit']->id)->all();
        abort_if($unitIds === [], 404);

        $persons = Ownership::whereIn('unit_id', $unitIds)->whereIn('person_id', $access->personIds())->get()->groupBy('unit_id')->map(fn ($rows) => $rows->first()->person_id);

        return collect($unitIds)->mapWithKeys(fn ($id) => [$id => $persons[$id] ?? null])->all();
    }

    private function enabled(): bool
    {
        return (bool) ($this->current->get()->settings['portal_assembly'] ?? true);
    }

    public function show(Request $request, Assembly $assembly): Response
    {
        $own = $this->ownedUnits($request, $assembly);
        abort_unless(in_array($assembly->status, [AssemblyStatus::Invited, AssemblyStatus::Held, AssemblyStatus::Closed], true), 404);

        $assembly->load(['building:id,name', 'items']);
        $live = $assembly->status === AssemblyStatus::Held;
        $closed = $assembly->status === AssemblyStatus::Closed;
        $attendance = $assembly->attendances()->whereIn('unit_id', array_keys($own))->get()->keyBy('unit_id');
        $votes = Vote::whereIn('agenda_item_id', $assembly->items->pluck('id'))->whereIn('unit_id', array_keys($own))->get()->groupBy('agenda_item_id');
        $units = Unit::with(['type:id,name', 'entrance:id,name', 'ownerships'])->whereIn('id', array_keys($own))->get()->sortBy(fn ($u) => str_pad($u->number, 6, '0', STR_PAD_LEFT))->values();
        $userId = $request->user()->getKey();
        $quorum = $this->assemblies->quorum($assembly);

        return Inertia::render('Tenant/Portal/Assembly', [
            'assembly' => [
                'id' => $assembly->id, 'building' => $assembly->building->name, 'type_label' => $assembly->type->label(), 'status' => $assembly->status->value,
                'status_label' => $assembly->status->label(), 'at' => $assembly->scheduled_at->format('d.m.Y H:i'), 'location' => $assembly->location,
                'meeting_url' => $assembly->status === AssemblyStatus::Closed ? null : $assembly->meeting_url, 'meeting_note' => $assembly->status === AssemblyStatus::Closed ? null : $assembly->meeting_note,
                'quorum_required_pct' => $assembly->quorum_required_bp / 100,
                'meeting_ended' => $assembly->meeting_ended_at !== null,
                // Voting without attending (ЗУЕС чл. 17а) is by a signed declaration to the board: the portal only tells the owner, it cannot take the vote.
                'non_attendance_until' => $assembly->non_attendance_voting && $assembly->acceptsDeclarations() ? $assembly->non_attendance_ends_on->format('d.m.Y') : null,
            ],
            'enabled' => $this->enabled(),
            'quorum' => $live || $closed ? ['present_pct' => round($quorum->percent(), 2), 'reached' => $quorum->reached, 'required_pct' => $assembly->quorum_required_bp / 100] : null,
            'units' => $units->map(function ($u) use ($attendance, $userId) {
                $a = $attendance[$u->id] ?? null;

                return [
                    'id' => $u->id, 'label' => $u->label(), 'co_owned' => $u->isCoOwned(), 'present' => $a !== null, 'by_me' => $a !== null && $a->recorded_via === 'online' && $a->recorded_by === $userId,
                    'via' => $a?->recorded_via,
                ];
            })->values(),
            'items' => $assembly->items->map(function (AgendaItem $i) use ($assembly, $votes, $closed, $userId) {
                return [
                    'id' => $i->id, 'position' => $i->position, 'title' => $i->title, 'description' => $i->description, 'proposal_text' => $i->proposal_text,
                    'decision_label' => $i->decision_type->label(), 'voted' => $i->decision_type->isVoted(), 'also_by_objects' => $i->also_by_objects,
                    'excluded_unit_ids' => $this->assemblies->excludedUnits($assembly, $i)->pluck('id')->values(),
                    // The running count is not shown while the meeting is on: only the final result, after the meeting is closed.
                    'result_label' => $closed ? __('enums.agenda_result.'.(! $i->decision_type->isVoted() ? 'informational' : ($i->result ?? 'no_decision'))) : null,
                    'result' => $closed ? (! $i->decision_type->isVoted() ? 'informational' : ($i->result ?? 'no_decision')) : null,
                    'for_pct' => $closed && $i->decision_type->isVoted() ? $i->for_pct : null,
                    'against_pct' => $closed && $i->decision_type->isVoted() ? $i->against_pct : null,
                    'abstain_pct' => $closed && $i->decision_type->isVoted() ? $i->abstain_pct : null,
                    // unit id => { choice, mine (may still change it myself) }
                    'my_votes' => ($votes[$i->id] ?? collect())->mapWithKeys(fn (Vote $v) => [$v->unit_id => ['choice' => $v->choice->value, 'mine' => $v->recorded_via === 'online' && $v->recorded_by === $userId]]),
                ];
            })->values(),
            'choices' => collect(VoteChoice::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()])->values(),
        ]);
    }

    public function attend(Request $request, Assembly $assembly): RedirectResponse
    {
        $own = $this->ownedUnits($request, $assembly);
        abort_unless($this->enabled(), 403);

        $data = $request->validate(['unit_ids' => ['required', 'array', 'min:1'], 'unit_ids.*' => ['uuid', Rule::in(array_keys($own))]]);

        $this->assemblies->selfCheckIn($assembly, $request->user(), array_intersect_key($own, array_flip($data['unit_ids'])));

        return back()->with('success', __('assemblies.portal.checked_in'));
    }

    public function vote(Request $request, Assembly $assembly, AgendaItem $item): RedirectResponse
    {
        $own = $this->ownedUnits($request, $assembly);
        abort_unless($this->enabled(), 403);
        abort_unless($item->assembly_id === $assembly->id, 404);

        $data = $request->validate(['votes' => ['required', 'array', 'min:1'], 'votes.*' => ['required', Rule::enum(VoteChoice::class)]]);
        abort_if(array_diff(array_keys($data['votes']), array_keys($own)) !== [], 404);

        $this->assemblies->selfVote($assembly, $item, $request->user(), $data['votes']);

        return back()->with('success', __('assemblies.portal.voted'));
    }
}
