<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Documents\DocumentService;
use App\Domain\Portal\PortalAccess;
use App\Domain\Signals\SignalService;
use App\Enums\DocumentCategory;
use App\Enums\DocumentVisibility;
use App\Enums\SignalCategory;
use App\Enums\SignalStatus;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\Signal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Signals in the portal. Owners and residents see every signal of the buildings they live in, so they know what is already reported and
 * what is being done (no second signal for the same broken lift). About someone else's signal they see only what concerns the building:
 * what, where, its state and the public comments, never who reported it, the unit or the photos (which may be of a home). Their own
 * signals stay theirs to follow and comment on, even after they move out. Never the priority, assignee, supplier or internal notes.
 */
class PortalSignalController extends Controller
{
    public function __construct(private SignalService $signals, private DocumentService $documents) {}

    private function mine(Request $request)
    {
        return Signal::where('reported_by_user_id', $request->user()->getKey());
    }

    /** Their own, and every one in their buildings. */
    private function visible(Request $request)
    {
        $buildings = PortalAccess::for($request->user())->buildingIds();

        return Signal::where(fn ($q) => $q->where('reported_by_user_id', $request->user()->getKey())->orWhereIn('building_id', $buildings));
    }

    private function isMine(Request $request, Signal $signal): bool
    {
        return $signal->reported_by_user_id === $request->user()->getKey();
    }

    public function index(Request $request): Response
    {
        $scope = $request->query('scope') === 'mine' ? 'mine' : 'building';
        $term = trim((string) $request->query('q', ''));
        $closed = array_map(fn (SignalStatus $s) => $s->value, array_filter(SignalStatus::cases(), fn (SignalStatus $s) => ! $s->isOpen()));

        // The open ones first: what is still being dealt with is what a neighbour about to report the same thing needs to see.
        $list = ($scope === 'mine' ? $this->mine($request) : $this->visible($request))
            ->with('building:id,name')
            // By title (and place, as on the staff list): "асансьор" finds the lift that is already reported.
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q->where('title', 'like', "%{$term}%")->orWhere('location', 'like', "%{$term}%")))
            ->orderByRaw('case when status in ('.implode(',', array_fill(0, count($closed), '?')).') then 1 else 0 end', array_values($closed))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('Tenant/Portal/Signals/Index', [
            'scope' => $scope,
            'q' => $term,
            'signals' => $list->through(fn (Signal $s) => [
                'id' => $s->id, 'title' => $s->title, 'building' => $s->building->name, 'status' => $s->status->value, 'status_label' => $s->status->label(),
                'open' => $s->status->isOpen(), 'category_label' => $s->category->label(), 'at' => $s->created_at->format('d.m.Y'), 'mine' => $this->isMine($request, $s),
            ]),
        ]);
    }

    public function create(Request $request): Response
    {
        $access = PortalAccess::for($request->user());

        return Inertia::render('Tenant/Portal/Signals/Form', [
            'units' => $access->units()->map(fn ($r) => ['id' => $r['unit']->id, 'building_id' => $r['unit']->building_id, 'label' => $r['unit']->label()])->values(),
            'buildings' => $access->units()->map(fn ($r) => $r['unit']->building)->unique('id')->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
            'categories' => collect(SignalCategory::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()])->values(),
            // What is already reported and still open in their buildings, shown above the form so the same thing is not reported twice.
            'open_signals' => Signal::whereIn('building_id', $access->buildingIds())
                ->whereIn('status', array_map(fn (SignalStatus $s) => $s->value, array_values(array_filter(SignalStatus::cases(), fn (SignalStatus $s) => $s->isOpen()))))
                ->latest()->limit(30)->get()
                ->map(fn (Signal $s) => ['id' => $s->id, 'title' => $s->title, 'building_id' => $s->building_id, 'category_label' => $s->category->label(), 'status_label' => $s->status->label(), 'at' => $s->created_at->format('d.m.Y')])
                ->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $access = PortalAccess::for($request->user());

        $data = $request->validate([
            'building_id' => ['required', Rule::in($access->buildingIds())],
            'unit_id' => ['nullable', Rule::in($access->unitIds())],
            'category' => ['required', Rule::enum(SignalCategory::class)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'location' => ['nullable', 'string', 'max:255'],
            'photos' => ['nullable', 'array', 'max:3'],
            'photos.*' => ['file', 'max:5120', 'mimes:jpg,jpeg,png'],
        ]);

        $unit = $access->units()->first(fn ($r) => $r['unit']->id === ($data['unit_id'] ?? null))['unit'] ?? null;
        if ($unit && $unit->building_id !== $data['building_id']) {
            throw ValidationException::withMessages(['unit_id' => __('units.entrance_mismatch')]);
        }

        $signal = $this->signals->create([
            'building_id' => $data['building_id'], 'unit_id' => $data['unit_id'] ?? null, 'category' => $data['category'], 'title' => $data['title'],
            'description' => $data['description'] ?? null, 'location' => $data['location'] ?? null,
            'reporter_person_id' => $access->personIds()->first(),
        ], $request->user());

        foreach ($request->file('photos', []) as $i => $photo) {
            $this->documents->store($photo, [
                'name' => $data['title'].' ('.($i + 1).')', 'category' => DocumentCategory::Photo->value, 'visibility' => DocumentVisibility::Staff->value,
                'building_id' => $signal->building_id, 'documentable_type' => 'signal', 'documentable_id' => $signal->id,
            ], $request->user());
        }

        $this->signals->notifyStaffOfNew($signal);

        return redirect()->route('tenant.portal.signals.show', ['signal' => $signal->id])->with('success', __('portal.signal_sent'));
    }

    public function show(Request $request, Signal $signal): Response
    {
        abort_unless($this->visible($request)->whereKey($signal->getKey())->exists(), 404);
        $mine = $this->isMine($request, $signal);

        $signal->load(['building:id,name', 'unit.type:id,name', 'unit.entrance:id,name', 'comments' => fn ($q) => $q->where('internal', false), 'comments.user:id,name']);

        // On a neighbour's signal the reporter's own comments are signed "the reporter", not with their name; staff sign with theirs.
        $author = fn ($c) => ! $mine && $c->user_id !== null && $c->user_id === $signal->reported_by_user_id ? __('portal.signal_reporter') : $c->user?->name;

        return Inertia::render('Tenant/Portal/Signals/Show', [
            'signal' => [
                'id' => $signal->id, 'title' => $signal->title, 'description' => $signal->description, 'location' => $signal->location, 'building' => $signal->building->name,
                'unit' => $mine ? $signal->unit?->label() : null, 'category_label' => $signal->category->label(), 'status' => $signal->status->value, 'status_label' => $signal->status->label(),
                'open' => $signal->status->isOpen(), 'created_at' => $signal->created_at->format('d.m.Y H:i'), 'resolved_at' => $signal->resolved_at?->format('d.m.Y H:i'),
                'mine' => $mine,
                'comments' => $signal->comments->map(fn ($c) => ['id' => $c->id, 'body' => $c->body, 'user' => $author($c), 'mine' => $c->user_id === $request->user()->getKey(), 'at' => $c->created_at->format('d.m.Y H:i')])->values(),
                'photos' => $mine ? Document::attachedTo('signal', $signal->id)->get()->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values() : [],
            ],
        ]);
    }

    public function comment(Request $request, Signal $signal): RedirectResponse
    {
        // Only the reporter talks to the staff on a signal; neighbours follow it.
        abort_unless($this->isMine($request, $signal), 404);

        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        $this->signals->comment($signal, $data['body'], false, $request->user());

        return back()->with('success', __('signals.commented'));
    }
}
