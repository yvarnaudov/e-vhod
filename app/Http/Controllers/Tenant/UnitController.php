<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\AnimalSpecies;
use App\Enums\ChargeStatus;
use App\Enums\MembershipStatus;
use App\Enums\OccupancyKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\UnitRequest;
use App\Http\Resources\UnitResource;
use App\Models\Building;
use App\Models\Charge;
use App\Models\DebtStatement;
use App\Models\Entrance;
use App\Models\Payment;
use App\Models\Person;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\UnitType;
use App\Support\Money;
use App\Tenancy\PersonScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class UnitController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('units.view');

        $units = Unit::query()
            ->with(['building:id,name', 'entrance:id,name', 'type:id,name'])
            ->when($request->query('type'), fn ($q, $id) => $q->where('unit_type_id', $id))
            ->when($request->query('q'), fn ($q, $term) => $q->where('number', 'like', "%{$term}%"))
            ->orderBy('building_id')->orderBy('entrance_id')->orderByRaw('CAST(number AS UNSIGNED)')->orderBy('number')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('Tenant/Units/Index', [
            'units' => UnitResource::collection($units),
            'filters' => $request->only(['type', 'q']),
            'types' => UnitType::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('units.manage');

        return Inertia::render('Tenant/Units/Form', ['unit' => null, ...$this->formOptions(), 'defaults' => $request->only('building')]);
    }

    public function store(UnitRequest $request): RedirectResponse
    {
        $unit = Unit::create($request->validated());

        return redirect()->route('tenant.units.show', ['unit' => $unit->id])->with('success', __('units.created'));
    }

    public function show(Unit $unit): Response
    {
        Gate::authorize('units.view');

        $unit->load([
            'building:id,name', 'entrance:id,name', 'type:id,name',
            'ownerships.person:id,name,phone,email', 'occupancies.person:id,name', 'animals', 'absences',
        ]);

        $activeShares = $unit->ownerships->filter->isActive()->sum(fn ($o) => $o->share());

        return Inertia::render('Tenant/Units/Show', [
            'unit' => UnitResource::make($unit)->resolve(),
            'resident_count' => $unit->residentCount(),
            'ownerships' => $unit->ownerships->map(fn ($o) => [
                'id' => $o->id,
                'person' => $o->person->only(['id', 'name', 'phone', 'email']),
                'share_numerator' => $o->share_numerator,
                'share_denominator' => $o->share_denominator,
                'valid_from' => $o->valid_from?->toDateString(),
                'valid_to' => $o->valid_to?->toDateString(),
                'active' => $o->isActive(),
                'is_primary_contact' => $o->is_primary_contact,
            ])->values(),
            // Shares of active owners should add up to 1 (whole unit). Soft warning, not a hard rule.
            'shares_ok' => $unit->ownerships->isEmpty() || abs($activeShares - 1) < 0.0001,
            'occupancies' => $unit->occupancies->map(fn ($o) => [
                'id' => $o->id,
                'person' => $o->person->only(['id', 'name']),
                'kind' => $o->kind->value,
                'kind_label' => $o->kind->label(),
                'valid_from' => $o->valid_from?->toDateString(),
                'valid_to' => $o->valid_to?->toDateString(),
                'fee_exempt_until' => $o->fee_exempt_until?->toDateString(),
            ])->values(),
            'animals' => $unit->animals->sortBy('created_at')->map(fn ($a) => [
                'id' => $a->id, 'species' => $a->species->value, 'species_label' => $a->species->label(), 'name' => $a->name,
                'vet_passport_number' => $a->vet_passport_number, 'taken_out' => $a->taken_out, 'registered_on' => $a->registered_on?->toDateString(),
            ])->values(),
            'absences' => $unit->absences->sortBy('from_on')->map(fn ($a) => ['id' => $a->id, 'from_on' => $a->from_on->toDateString(), 'to_on' => $a->to_on?->toDateString(), 'note' => $a->note])->values(),
            'species' => collect(AnimalSpecies::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'declaration_filed_on' => $unit->declaration_filed_on?->toDateString(),
            'statement' => $this->statement($unit),
            'persons' => Person::orderBy('name')->get(['id', 'name']),
            'members' => $this->membersWithoutPerson(),
            'kinds' => collect(OccupancyKind::cases())->map(fn ($k) => ['value' => $k->value, 'label' => $k->label()]),
            'can' => ['manage' => request()->user()->can('units.manage')],
        ]);
    }

    public function edit(Unit $unit): Response
    {
        Gate::authorize('units.manage');

        return Inertia::render('Tenant/Units/Form', [
            // The kind is loaded for the way back: «Гараж 5», not just «5».
            'unit' => UnitResource::make($unit->load('type:id,name'))->resolve(),
            ...$this->formOptions(),
            'defaults' => [],
        ]);
    }

    public function update(UnitRequest $request, Unit $unit): RedirectResponse
    {
        $unit->update($request->validated());

        return redirect()->route('tenant.units.show', ['unit' => $unit->id])->with('success', __('units.updated'));
    }

    public function destroy(Unit $unit): RedirectResponse
    {
        Gate::authorize('units.manage');

        $unit->delete();

        return redirect()->route('tenant.units.index')->with('success', __('units.deleted'));
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'entrances' => Entrance::orderBy('name')->get(['id', 'name', 'building_id']),
            'types' => UnitType::orderBy('name')->get(['id', 'name']),
        ];
    }

    /**
     * Active members of the organization who have no person record yet, so they can be picked as an owner or a resident
     * (the person is made from the account on saving). Only offered to someone who may create persons.
     *
     * @return list<array{user_id: string, name: string, email: string}>
     */
    private function membersWithoutPerson(): array
    {
        if (! request()->user()->can('persons.manage')) {
            return [];
        }

        // Look at every person of the organization: a limited member must not be offered someone who already has a record in another building.
        $linked = Person::withoutGlobalScope(PersonScope::class)->whereNotNull('user_id')->select('user_id');

        return TenantMembership::where('status', MembershipStatus::Active)
            ->whereNotIn('user_id', $linked)
            ->with('user:id,name,email')
            ->get()
            ->map(fn (TenantMembership $m) => ['user_id' => $m->user_id, 'name' => $m->user->name, 'email' => $m->user->email])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /** Charges of one unit (newest first) and its running balance. @return array<string, mixed> */
    private function statement(Unit $unit): array
    {
        $charges = Charge::where('unit_id', $unit->id)->orderByDesc('period')->orderByDesc('created_at')->get();
        $active = $charges->where('status', '!=', ChargeStatus::Void);

        $credit = (int) Payment::where('unit_id', $unit->id)->whereNull('voided_at')->sum('unallocated_minor');
        $outstanding = (int) ($active->sum('amount_minor') - $active->sum('paid_minor'));

        return [
            'payments' => Payment::where('unit_id', $unit->id)->orderByDesc('received_on')->orderByDesc('receipt_number')->limit(10)->get()->map(fn (Payment $p) => [
                'id' => $p->id, 'receipt_number' => $p->receipt_number, 'received_on' => $p->received_on->toDateString(),
                'amount' => Money::format($p->amount_minor), 'method_label' => $p->method->label(), 'void' => $p->isVoid(),
            ])->values(),
            'credit' => Money::format($credit),
            'can_record' => request()->user()->can('payments.record'),
            'rows' => $charges->take(36)->map(fn (Charge $c) => [
                'id' => $c->id,
                'period' => $c->period,
                'description' => $c->description,
                'amount' => Money::format($c->amount_minor),
                'paid' => Money::format($c->paid_minor),
                'due_date' => $c->due_date->toDateString(),
                'status' => $c->status->value,
                'status_label' => $c->status->label(),
                'overdue' => in_array($c->status, [ChargeStatus::Open, ChargeStatus::Partial], true) && $c->due_date->isPast(),
            ])->values(),
            'outstanding' => Money::format($outstanding),
            'due' => Money::format(max(0, $outstanding - $credit)), // what is still owed once the advance is counted; an overpayment shows as the advance
            'overdue' => Money::format((int) $active->filter(fn (Charge $c) => $c->due_date->isPast())->sum(fn (Charge $c) => $c->outstandingMinor())),
            'currency' => $unit->building->tenant()->value('currency') ?? 'EUR',
            'can_view' => request()->user()->can('charges.view'),
            // The documents about debts (ЗУЕС чл. 23, ал. 1, т. 12 and чл. 38, ал. 2): what was issued, and whether there is anything overdue to claim.
            'issued' => DebtStatement::where('unit_id', $unit->id)->latest('seq')->limit(5)->get()->map(fn (DebtStatement $d) => [
                'id' => $d->id, 'number' => $d->number, 'issued_on' => $d->issued_on->toDateString(), 'has_debts' => $d->has_debts, 'requested_by' => $d->requested_by,
            ])->values(),
            'can_application' => $active->filter(fn (Charge $c) => $c->due_date->isPast() && $c->outstandingMinor() > 0)->isNotEmpty(),
        ];
    }
}
