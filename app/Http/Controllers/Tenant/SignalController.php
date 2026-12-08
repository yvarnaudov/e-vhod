<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Signals\SignalService;
use App\Enums\MembershipStatus;
use App\Enums\SignalCategory;
use App\Enums\SignalPriority;
use App\Enums\SignalStatus;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Document;
use App\Models\Person;
use App\Models\Signal;
use App\Models\Supplier;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SignalController extends Controller
{
    public function __construct(private SignalService $signals) {}

    public function index(Request $request): Response
    {
        Gate::authorize('signals.view');

        $status = $request->query('status', 'open');

        $list = Signal::query()->with(['building:id,name', 'unit.type:id,name', 'unit.entrance:id,name', 'assignee:id,name'])
            ->when($status === 'open', fn ($q) => $q->whereIn('status', array_map(fn ($s) => $s->value, array_filter(SignalStatus::cases(), fn ($s) => $s->isOpen()))))
            ->when(! in_array($status, ['open', 'all'], true), fn ($q) => $q->where('status', $status))
            ->when($request->query('category'), fn ($q, $c) => $q->where('category', $c))
            ->when($request->query('priority'), fn ($q, $p) => $q->where('priority', $p))
            ->when($request->boolean('mine'), fn ($q) => $q->where('assigned_to_user_id', $request->user()->getKey()))
            ->when($request->query('q'), fn ($q, $t) => $q->where(fn ($q) => $q->where('title', 'like', "%{$t}%")->orWhere('location', 'like', "%{$t}%")))
            ->orderByRaw("case priority when 'urgent' then 0 when 'high' then 1 when 'normal' then 2 else 3 end")->latest()
            ->paginate(25)->withQueryString();

        return Inertia::render('Tenant/Signals/Index', [
            'signals' => $list->through(fn (Signal $s) => $this->present($s)),
            'filters' => ['status' => $status] + $request->only(['category', 'priority', 'mine', 'q']),
            'categories' => $this->options(SignalCategory::class),
            'priorities' => $this->options(SignalPriority::class),
            'statuses' => $this->options(SignalStatus::class),
            'can' => ['manage' => $request->user()->can('signals.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('signals.manage');

        return Inertia::render('Tenant/Signals/Form', ['signal' => null, ...$this->formOptions(), 'defaults' => $request->only(['building', 'unit'])]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('signals.manage');

        $signal = $this->signals->create($this->validated($request), $request->user());

        return redirect()->route('tenant.signals.show', ['signal' => $signal->id])->with('success', __('signals.created'));
    }

    public function show(Request $request, Signal $signal): Response
    {
        Gate::authorize('signals.view');

        $signal->load(['building:id,name', 'unit.type:id,name', 'unit.entrance:id,name', 'reporter:id,name,phone', 'author:id,name', 'assignee:id,name', 'supplier:id,name', 'comments.user:id,name']);

        return Inertia::render('Tenant/Signals/Show', [
            'signal' => $this->present($signal) + [
                'description' => $signal->description, 'location' => $signal->location, 'reporter' => $signal->reporter?->only(['name', 'phone']),
                'author' => $signal->author?->name, 'supplier' => $signal->supplier?->name, 'resolved_at' => $signal->resolved_at?->format('Y-m-d H:i'),
                'assigned_to_user_id' => $signal->assigned_to_user_id, 'supplier_id' => $signal->supplier_id, 'status_value' => $signal->status->value,
                'comments' => $signal->comments->map(fn ($c) => [
                    'id' => $c->id, 'body' => $c->body, 'internal' => $c->internal, 'user' => $c->user?->name, 'at' => $c->created_at->format('Y-m-d H:i'),
                ])->values(),
                'photos' => Document::attachedTo('signal', $signal->id)->latest()->get()->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'size' => $d->sizeLabel()])->values(),
            ],
            'statuses' => $this->options(SignalStatus::class),
            'members' => $this->assignableMembers(),
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'can' => [
                'manage' => $request->user()->can('signals.manage'),
                'documents' => $request->user()->can('documents.manage'),
                'photos' => $request->user()->can('documents.view'),
            ],
        ]);
    }

    public function edit(Signal $signal): Response
    {
        Gate::authorize('signals.manage');

        return Inertia::render('Tenant/Signals/Form', [
            'signal' => [
                ...$signal->only(['id', 'building_id', 'unit_id', 'reporter_person_id', 'title', 'description', 'location', 'assigned_to_user_id', 'supplier_id']),
                'category' => $signal->category->value, 'priority' => $signal->priority->value,
            ],
            ...$this->formOptions(), 'defaults' => [],
        ]);
    }

    public function update(Request $request, Signal $signal): RedirectResponse
    {
        Gate::authorize('signals.manage');

        $data = $this->validated($request);
        $assignee = $data['assigned_to_user_id'];
        unset($data['assigned_to_user_id']);

        $signal->update($data);
        $this->signals->assign($signal, $assignee);

        return redirect()->route('tenant.signals.show', ['signal' => $signal->id])->with('success', __('signals.updated'));
    }

    public function destroy(Signal $signal): RedirectResponse
    {
        Gate::authorize('signals.manage');

        $signal->delete();

        return redirect()->route('tenant.signals.index')->with('success', __('signals.deleted'));
    }

    public function status(Request $request, Signal $signal): RedirectResponse
    {
        Gate::authorize('signals.manage');

        $data = $request->validate(['status' => ['required', Rule::enum(SignalStatus::class)]]);
        $this->signals->changeStatus($signal, SignalStatus::from($data['status']), $request->user());

        return back()->with('success', __('signals.status_changed'));
    }

    public function assign(Request $request, Signal $signal): RedirectResponse
    {
        Gate::authorize('signals.manage');

        $data = $request->validate(['assigned_to_user_id' => ['nullable', 'uuid'], 'supplier_id' => ['nullable', TenantRule::exists('suppliers', true)]]);
        $this->assertAssignable($data['assigned_to_user_id'] ?? null);

        $signal->update(['supplier_id' => $data['supplier_id'] ?? null]);
        $this->signals->assign($signal, $data['assigned_to_user_id'] ?? null);

        return back()->with('success', __('signals.assigned'));
    }

    public function comment(Request $request, Signal $signal): RedirectResponse
    {
        Gate::authorize('signals.view');

        $data = $request->validate(['body' => ['required', 'string', 'max:5000'], 'internal' => ['boolean']]);
        // Only managers may write internal notes; everybody else's comments are public.
        $internal = (bool) ($data['internal'] ?? false) && $request->user()->can('signals.manage');

        $this->signals->comment($signal, $data['body'], $internal, $request->user());

        return back()->with('success', __('signals.commented'));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'unit_id' => ['nullable', TenantRule::exists('units', true)],
            'reporter_person_id' => ['nullable', TenantRule::exists('persons', true)],
            'category' => ['required', Rule::enum(SignalCategory::class)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'location' => ['nullable', 'string', 'max:255'],
            'priority' => ['required', Rule::enum(SignalPriority::class)],
            'assigned_to_user_id' => ['nullable', 'uuid'],
            'supplier_id' => ['nullable', TenantRule::exists('suppliers', true)],
        ]);

        if (! empty($data['unit_id']) && ! Unit::where('id', $data['unit_id'])->where('building_id', $data['building_id'])->exists()) {
            throw ValidationException::withMessages(['unit_id' => __('units.entrance_mismatch')]);
        }
        $this->assertAssignable($data['assigned_to_user_id'] ?? null);

        return $data + ['unit_id' => null, 'reporter_person_id' => null, 'description' => null, 'location' => null, 'assigned_to_user_id' => null, 'supplier_id' => null];
    }

    private function assertAssignable(?string $userId): void
    {
        if ($userId !== null && ! TenantMembership::where('user_id', $userId)->where('status', MembershipStatus::Active)->exists()) {
            throw ValidationException::withMessages(['assigned_to_user_id' => __('signals.assignee_invalid')]);
        }
    }

    /** Active staff and portal users of this organization. @return list<array{id: string, name: string}> */
    private function assignableMembers(): array
    {
        return TenantMembership::where('status', MembershipStatus::Active)->with('user:id,name')->get()
            ->map(fn ($m) => ['id' => $m->user_id, 'name' => $m->user->name])->sortBy('name')->values()->all();
    }

    /** @return array<string, mixed> */
    private function present(Signal $s): array
    {
        return [
            'id' => $s->id, 'title' => $s->title, 'building' => $s->building->name, 'unit' => $s->unit?->label(), 'category_label' => $s->category->label(),
            'priority' => $s->priority->value, 'priority_label' => $s->priority->label(), 'status' => $s->status->value, 'status_label' => $s->status->label(),
            'assignee' => $s->assignee?->name, 'created_at' => $s->created_at->format('Y-m-d H:i'),
        ];
    }

    /** @return list<array{value: string, label: string}> */
    private function options(string $enum): array
    {
        return collect($enum::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()])->all();
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'units' => Unit::with(['type:id,name', 'entrance:id,name'])->orderByRaw('CAST(number AS UNSIGNED)')->get()->map(fn (Unit $u) => ['id' => $u->id, 'building_id' => $u->building_id, 'label' => $u->label()]),
            'persons' => Person::orderBy('name')->get(['id', 'name']),
            'categories' => $this->options(SignalCategory::class),
            'priorities' => $this->options(SignalPriority::class),
            'members' => $this->assignableMembers(),
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
        ];
    }
}
