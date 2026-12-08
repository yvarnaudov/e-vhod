<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Contract;
use App\Models\Document;
use App\Models\Supplier;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Contracts with suppliers; reminders before they end come from `contracts:remind`. Same rights as suppliers. */
class ContractController extends Controller
{
    private function authorizeView(): void
    {
        abort_unless(Gate::any(['suppliers.manage', 'expenses.view']), 403);
    }

    public function index(Request $request): Response
    {
        $this->authorizeView();

        $state = $request->query('state');
        $contracts = Contract::with('supplier:id,name', 'building:id,name')
            ->orderByRaw('ends_on is null, ends_on')->get()
            ->when($state, fn ($c) => $c->filter(fn (Contract $x) => $x->state() === $state))
            ->values();

        return Inertia::render('Tenant/Contracts/Index', [
            'contracts' => $contracts->map(fn (Contract $c) => $this->present($c)),
            'filters' => ['state' => $state],
            'states' => collect([Contract::EXPIRING, Contract::ACTIVE, Contract::EXPIRED, Contract::OPEN_ENDED])->map(fn ($s) => ['value' => $s, 'label' => __("contracts.state.{$s}")]),
            'can' => ['manage' => $request->user()->can('suppliers.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('suppliers.manage');

        return Inertia::render('Tenant/Contracts/Form', ['contract' => null, ...$this->formOptions(), 'defaults' => $request->only('building', 'supplier')]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('suppliers.manage');

        $contract = Contract::create($this->validated($request));

        return redirect()->route('tenant.contracts.show', ['contract' => $contract->id])->with('success', __('contracts.created'));
    }

    public function show(Request $request, Contract $contract): Response
    {
        $this->authorizeView();

        $contract->load('supplier:id,name', 'building:id,name');

        return Inertia::render('Tenant/Contracts/Show', [
            'contract' => $this->present($contract) + ['notes' => $contract->notes, 'starts_on' => $contract->starts_on->toDateString(), 'renewal_notice_days' => $contract->renewal_notice_days],
            'documents' => Document::attachedTo('contract', $contract->id)->latest()->get()->map(fn ($d) => [
                'id' => $d->id, 'name' => $d->name, 'category_label' => $d->category->label(), 'size' => $d->sizeLabel(), 'created_at' => $d->created_at->format('d.m.Y'),
            ])->values(),
            'can_documents' => ['view' => $request->user()->can('documents.view'), 'manage' => $request->user()->can('documents.manage')],
            'can' => ['manage' => $request->user()->can('suppliers.manage')],
        ]);
    }

    public function edit(Contract $contract): Response
    {
        Gate::authorize('suppliers.manage');

        return Inertia::render('Tenant/Contracts/Form', [
            'contract' => [
                'id' => $contract->id, 'building_id' => $contract->building_id, 'supplier_id' => $contract->supplier_id, 'subject' => $contract->subject,
                'starts_on' => $contract->starts_on->toDateString(), 'ends_on' => $contract->ends_on?->toDateString(),
                'amount' => $contract->amount_minor === null ? '' : Money::format($contract->amount_minor),
                'renewal_notice_days' => $contract->renewal_notice_days, 'notes' => $contract->notes,
            ],
            ...$this->formOptions(), 'defaults' => [],
        ]);
    }

    public function update(Request $request, Contract $contract): RedirectResponse
    {
        Gate::authorize('suppliers.manage');

        $contract->update($this->validated($request));

        return redirect()->route('tenant.contracts.show', ['contract' => $contract->id])->with('success', __('contracts.updated'));
    }

    public function destroy(Contract $contract): RedirectResponse
    {
        Gate::authorize('suppliers.manage');

        $contract->delete();

        return redirect()->route('tenant.contracts.index')->with('success', __('contracts.deleted'));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'supplier_id' => ['required', TenantRule::exists('suppliers', true)],
            'subject' => ['required', 'string', 'max:255'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'amount' => ['nullable', function ($attribute, $value, $fail) {
                if ($value !== null && $value !== '' && (! Money::isValid($value) || Money::parse($value) < 0)) {
                    $fail(__('fees.invalid_amount'));
                }
            }],
            'renewal_notice_days' => ['required', 'integer', 'between:0,365'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $data['amount_minor'] = ($data['amount'] ?? '') === '' ? null : Money::parse($data['amount']);
        unset($data['amount']);
        $data['currency'] = app(CurrentTenant::class)->get()->currency;

        return $data;
    }

    /** @return array<string, mixed> */
    private function present(Contract $c): array
    {
        return [
            'id' => $c->id,
            'subject' => $c->subject,
            'supplier' => $c->supplier->name,
            'building' => $c->building->name,
            'ends_on' => $c->ends_on?->toDateString(),
            'days_left' => $c->daysLeft(),
            'state' => $c->state(),
            'state_label' => __('contracts.state.'.$c->state()),
            'amount' => $c->amount_minor === null ? null : Money::format($c->amount_minor),
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'suppliers' => Supplier::options(),
        ];
    }
}
