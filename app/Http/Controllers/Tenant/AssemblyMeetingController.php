<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Assemblies\AssemblyService;
use App\Enums\DecisionType;
use App\Enums\DeclarationForm;
use App\Enums\ProxyCertification;
use App\Enums\ProxyForm;
use App\Enums\ProxyKind;
use App\Enums\VoteChoice;
use App\Http\Controllers\Controller;
use App\Models\AbsenteeDeclaration;
use App\Models\AgendaItem;
use App\Models\Assembly;
use App\Models\Unit;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Everything that happens while the meeting is held: agenda editing before it, attendance and votes during it. */
class AssemblyMeetingController extends Controller
{
    public function __construct(private AssemblyService $assemblies) {}

    public function agenda(Request $request, Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');

        $data = $request->validate([
            'items' => ['present', 'array', 'max:50'],
            'items.*.id' => ['nullable', 'uuid'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:5000'],
            'items.*.decision_type' => ['required', Rule::enum(DecisionType::class)],
            'items.*.proposal_text' => ['nullable', 'string', 'max:5000'],
            'items.*.related_fee_schedule_id' => ['nullable', TenantRule::exists('fee_schedules')],
            'items.*.affected_person_id' => ['nullable', TenantRule::exists('persons')],
            'items.*.also_by_objects' => ['boolean'],
            'items.*.non_attendance' => ['boolean'],
        ]);

        $this->assemblies->syncAgenda($assembly, $data['items']);

        return back()->with('success', __('assemblies.agenda_saved'));
    }

    public function attendance(Request $request, Assembly $assembly): RedirectResponse
    {
        abort_unless(Gate::any(['votes.record', 'assemblies.manage']), 403);

        $data = $request->validate([
            'entries' => ['present', 'array'],
            'entries.*.unit_id' => ['required', TenantRule::exists('units', true), 'distinct'],
            'entries.*.attendee_person_id' => ['nullable', TenantRule::exists('persons', true)],
            'entries.*.proxy_name' => ['nullable', 'string', 'max:255'],
            'entries.*.proxy_kind' => ['nullable', Rule::enum(ProxyKind::class)],
            'entries.*.proxy_form' => ['nullable', Rule::enum(ProxyForm::class)],
            'entries.*.proxy_certification' => ['nullable', Rule::enum(ProxyCertification::class)],
            'entries.*.proxy_document' => ['nullable', 'string', 'max:255'], // required for a written or electronic authorization (ProxyRules)
            'entries.*.via' => ['nullable', Rule::in(['in_person', 'online'])],
        ]);

        $quorum = $this->assemblies->syncAttendance($assembly, $data['entries']);

        return back()->with($quorum->reached ? 'success' : 'warning', __($quorum->reached ? 'assemblies.attendance_saved_quorum' : 'assemblies.attendance_saved_no_quorum', ['pct' => number_format($quorum->percent(), 2, ',', '')]));
    }

    /** The manager confirms who joined by video: identity checked, and how (ЗУЕС чл. 16, ал. 1). */
    public function onlineParticipants(Request $request, Assembly $assembly): RedirectResponse
    {
        abort_unless(Gate::any(['votes.record', 'assemblies.manage']), 403);

        $data = $request->validate([
            'entries' => ['present', 'array'],
            'entries.*.unit_id' => ['required', TenantRule::exists('units', true), 'distinct'],
            'entries.*.verified' => ['boolean'],
            'entries.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        $this->assemblies->verifyOnlineIdentity($assembly, $data['entries'], $request->user());

        return back()->with('success', __('assemblies.identity_saved'));
    }

    public function votes(Request $request, Assembly $assembly, AgendaItem $item): RedirectResponse
    {
        abort_unless(Gate::any(['votes.record', 'assemblies.manage']), 403);
        abort_unless($item->assembly_id === $assembly->id, 404);

        $data = $request->validate([
            'votes' => ['present', 'array'],
            'votes.*' => ['nullable', Rule::enum(VoteChoice::class)],
        ]);

        $this->assemblies->syncVotes($assembly, $item, $data['votes'], $request->user());

        return back()->with('success', __('assemblies.votes_saved'));
    }

    /** The assembly decided that the marked points are also voted by declarations (ЗУЕС чл. 17а, ал. 3). */
    public function allowNonAttendance(Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');

        $this->assemblies->allowNonAttendance($assembly);

        return back()->with('success', __('assemblies.non_attendance_allowed', ['until' => $assembly->fresh()->non_attendance_ends_on->format('d.m.Y')]));
    }

    public function endMeeting(Assembly $assembly): RedirectResponse
    {
        Gate::authorize('assemblies.manage');

        $this->assemblies->endMeeting($assembly);

        return back()->with('success', __('assemblies.meeting_ended'));
    }

    /** Records a declaration that was handed in (a unit votes without attending). */
    public function declaration(Request $request, Assembly $assembly): RedirectResponse
    {
        abort_unless(Gate::any(['votes.record', 'assemblies.manage']), 403);

        $data = $request->validate([
            'unit_id' => ['required', TenantRule::exists('units', true)],
            'signer_name' => ['required', 'string', 'max:255'],
            'form' => ['required', Rule::enum(DeclarationForm::class)],
            'document_ref' => ['required', 'string', 'max:255'],
            'received_on' => ['required', 'date'],
            'choices' => ['required', 'array'],
            'choices.*' => ['nullable', Rule::enum(VoteChoice::class)],
        ]);

        $this->assemblies->recordDeclaration($assembly, Unit::findOrFail($data['unit_id']), $data, $data['choices'], $request->user());

        return back()->with('success', __('assemblies.declaration_saved'));
    }

    public function destroyDeclaration(AbsenteeDeclaration $declaration): RedirectResponse
    {
        abort_unless(Gate::any(['votes.record', 'assemblies.manage']), 403);

        $this->assemblies->removeDeclaration($declaration);

        return back()->with('success', __('assemblies.declaration_removed'));
    }
}
