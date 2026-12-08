<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Payments\PaymentService;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentRequest;
use App\Models\Charge;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Unit;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class PaymentController extends Controller
{
    public function __construct(private PaymentService $payments) {}

    public function index(Request $request): Response
    {
        Gate::authorize('payments.view');

        $query = Payment::query()
            ->with(['unit.type:id,name', 'unit.entrance:id,name', 'building:id,name'])
            ->when($request->query('unit'), fn ($q, $id) => $q->where('unit_id', $id))
            ->when($request->query('method'), fn ($q, $m) => $q->where('method', $m))
            ->when($request->query('from'), fn ($q, $d) => $q->whereDate('received_on', '>=', $d))
            ->when($request->query('to'), fn ($q, $d) => $q->whereDate('received_on', '<=', $d))
            ->when($request->query('status') === 'void', fn ($q) => $q->whereNotNull('voided_at'))
            ->when($request->query('status') === 'active', fn ($q) => $q->whereNull('voided_at'))
            ->when($request->query('q'), fn ($q, $term) => $q->where(fn ($q) => $q->where('receipt_number', 'like', "%{$term}%")->orWhere('reference', 'like', "%{$term}%")))
            ->orderByDesc('received_on')->orderByDesc('receipt_number');

        $total = (int) (clone $query)->reorder()->whereNull('voided_at')->sum('amount_minor');

        return Inertia::render('Tenant/Payments/Index', [
            'payments' => $query->paginate(50)->withQueryString()->through(fn (Payment $p) => $this->present($p)),
            'filters' => $request->only(['unit', 'method', 'from', 'to', 'status', 'q']),
            'methods' => collect(PaymentMethod::cases())->map(fn ($m) => ['value' => $m->value, 'label' => $m->label()]),
            'total' => Money::format($total),
            'can' => ['record' => $request->user()->can('payments.record')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('payments.record');

        return Inertia::render('Tenant/Payments/Create', [
            'units' => Unit::with(['type:id,name', 'entrance:id,name', 'building:id,name'])->orderBy('building_id')->orderByRaw('CAST(number AS UNSIGNED)')->get()
                ->map(fn (Unit $u) => ['id' => $u->id, 'label' => $u->label()]),
            'persons' => Person::orderBy('name')->get(['id', 'name']),
            // ePay payments arrive through the ePay protocol, they are not typed in.
            'methods' => collect(PaymentMethod::cases())->reject(fn ($m) => $m === PaymentMethod::Epay)->values()->map(fn ($m) => ['value' => $m->value, 'label' => $m->label()]),
            'unit_id' => $request->query('unit'),
            'today' => now()->toDateString(),
        ]);
    }

    /** JSON: the unit's outstanding charges and how an amount would be allocated automatically. */
    public function allocationPreview(Request $request): JsonResponse
    {
        Gate::authorize('payments.record');

        $data = $request->validate(['unit' => ['required', TenantRule::exists('units', true)], 'amount' => ['nullable', 'string']]);
        $unit = Unit::findOrFail($data['unit']);
        $amount = Money::isValid($data['amount'] ?? null) ? max(0, Money::parse($data['amount'])) : 0;

        $suggestion = $this->payments->suggest($unit, $amount);
        $credit = (int) Payment::where('unit_id', $unit->id)->whereNull('voided_at')->sum('unallocated_minor');

        return response()->json([
            'charges' => $this->payments->outstandingCharges($unit)->map(fn (Charge $c) => [
                'id' => $c->id,
                'description' => $c->description,
                'period' => $c->period,
                'due_date' => $c->due_date->toDateString(),
                'outstanding' => Money::format($c->outstandingMinor()),
                'suggested' => Money::format($suggestion['allocations'][$c->id] ?? 0),
                'overdue' => $c->due_date->isPast(),
            ])->values(),
            'remainder' => Money::format($suggestion['remainder']),
            'credit' => Money::format($credit),
        ]);
    }

    public function store(PaymentRequest $request): RedirectResponse
    {
        $unit = Unit::findOrFail($request->unit_id);

        $payment = $this->payments->record(
            $unit,
            Money::parse($request->amount),
            PaymentMethod::from($request->method),
            CarbonImmutable::parse($request->received_on),
            $request->user(),
            $request->only(['reference', 'note', 'payer_person_id']),
            $request->manualAllocations(),
        );

        return redirect()->route('tenant.payments.show', ['payment' => $payment->id])
            ->with('success', __('payments.recorded', ['number' => $payment->receipt_number]));
    }

    public function show(Request $request, Payment $payment): Response
    {
        Gate::authorize('payments.view');

        $payment->load(['unit.type:id,name', 'unit.entrance:id,name', 'building:id,name', 'payer:id,name', 'recorder:id,name', 'allocations.charge:id,description,period']);

        return Inertia::render('Tenant/Payments/Show', [
            'payment' => $this->present($payment) + [
                'note' => $payment->note,
                'payer' => $payment->payer?->name,
                'recorded_by' => $payment->recorder?->name,
                'unallocated' => Money::format($payment->unallocated_minor),
                'void_reason' => $payment->void_reason,
                'allocations' => $payment->allocations->map(fn ($a) => [
                    'id' => $a->id, 'description' => $a->charge->description, 'period' => $a->charge->period, 'amount' => Money::format($a->amount_minor),
                ])->values(),
            ],
            'can' => ['void' => $request->user()->can('payments.void')],
        ]);
    }

    public function void(Request $request, Payment $payment): RedirectResponse
    {
        Gate::authorize('payments.void');

        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        if ($payment->isVoid()) {
            return back()->with('error', __('payments.already_void'));
        }

        $this->payments->void($payment, $data['reason'], $request->user());

        return back()->with('success', __('payments.voided'));
    }

    public function receipt(Payment $payment, CurrentTenant $current): View
    {
        Gate::authorize('payments.view');

        $payment->load(['unit.type:id,name', 'unit.entrance:id,name', 'building:id,name', 'payer:id,name', 'recorder:id,name', 'allocations.charge:id,description']);

        return view('receipt', ['payment' => $payment, 'tenant' => $current->get()]);
    }

    /** @return array<string, mixed> */
    private function present(Payment $p): array
    {
        return [
            'id' => $p->id,
            'receipt_number' => $p->receipt_number,
            'received_on' => $p->received_on->toDateString(),
            'unit_id' => $p->unit_id,
            'unit' => $p->unit->label(),
            'amount' => Money::format($p->amount_minor),
            'currency' => $p->currency,
            'method' => $p->method->value,
            'method_label' => $p->method->label(),
            'reference' => $p->reference,
            'void' => $p->isVoid(),
        ];
    }
}
