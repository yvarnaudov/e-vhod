<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Fees\ChargeDigest;
use App\Domain\Fees\ChargeGenerator;
use App\Domain\Payments\PaymentService;
use App\Enums\ChargeStatus;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Charge;
use App\Models\FeeSchedule;
use App\Models\Unit;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ChargeController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('charges.view');

        $period = $request->query('period', now()->format('Y-m'));
        abort_unless($period === 'all' || ChargeGenerator::isValidPeriod($period), 404);

        $query = Charge::query()
            ->with(['unit.type:id,name', 'unit.entrance:id,name', 'building:id,name'])
            ->when($period !== 'all', fn ($q) => $q->where('period', $period))
            // «unpaid» is what the dashboard's «Дължимо общо» adds up: open and part-paid together.
            ->when($request->query('status'), fn ($q, $s) => $s === 'unpaid' ? $q->whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial]) : $q->where('status', $s))
            // The same rule as «Просрочено» on the dashboard: still unpaid (open or part-paid) and due before today.
            ->when($request->boolean('overdue'), fn ($q) => $q->whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])->whereDate('due_date', '<', today()))
            ->orderByDesc('period')->orderBy('building_id')->orderBy('unit_id');

        $charges = $query->paginate(50)->withQueryString();
        $totals = (clone $query)->reorder()->where('status', '!=', ChargeStatus::Void)
            ->selectRaw('coalesce(sum(amount_minor),0) as amount, coalesce(sum(paid_minor),0) as paid')->first();

        return Inertia::render('Tenant/Charges/Index', [
            'charges' => $charges->through(fn (Charge $c) => $this->present($c)),
            'filters' => ['period' => $period, 'status' => $request->query('status'), 'overdue' => $request->boolean('overdue')],
            'statuses' => collect(ChargeStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'totals' => ['amount' => Money::format((int) $totals->amount), 'paid' => Money::format((int) $totals->paid), 'outstanding' => Money::format((int) ($totals->amount - $totals->paid))],
            'can' => ['generate' => $request->user()->can('charges.generate')],
        ]);
    }

    /** Generate charges for ALL active schedules (optionally one building) for a period. */
    public function generate(Request $request): RedirectResponse
    {
        Gate::authorize('charges.generate');

        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'building_id' => ['nullable', TenantRule::exists('buildings', true)],
        ]);

        $generator = app(ChargeGenerator::class);
        $totals = ['created' => 0, 'skipped' => 0, 'zero' => 0];

        $schedules = FeeSchedule::where('active', true)->when($data['building_id'] ?? null, fn ($q, $id) => $q->where('building_id', $id))->get();
        foreach ($schedules as $schedule) {
            foreach ($generator->generate($schedule, $data['period']) as $key => $n) {
                $totals[$key] += $n;
            }
        }

        app(ChargeDigest::class)->send();

        return redirect()->route('tenant.charges.index', ['period' => $data['period']])->with('success', __('fees.generated', $totals));
    }

    public function create(Request $request): Response
    {
        Gate::authorize('charges.generate');

        return Inertia::render('Tenant/Charges/Create', [
            'units' => Unit::with(['type:id,name', 'entrance:id,name', 'building:id,name'])->orderBy('building_id')->orderByRaw('CAST(number AS UNSIGNED)')->get()
                ->map(fn (Unit $u) => ['id' => $u->id, 'label' => $u->label()]),
            'unit_id' => $request->query('unit'),
            'today' => now()->toDateString(),
        ]);
    }

    /** A one-off charge entered by hand (e.g. a repair share for a single unit). */
    public function store(Request $request, CurrentTenant $current): RedirectResponse
    {
        Gate::authorize('charges.generate');

        $data = $request->validate([
            'unit_id' => ['required', TenantRule::exists('units', true)],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', fn ($a, $v, $fail) => (Money::isValid($v) && Money::parse($v) > 0) ?: $fail(__('fees.invalid_amount'))],
            'due_date' => ['required', 'date'],
        ]);

        $unit = Unit::findOrFail($data['unit_id']);
        $due = CarbonImmutable::parse($data['due_date']);

        $charge = Charge::create([
            'building_id' => $unit->building_id,
            'unit_id' => $unit->id,
            'period' => $due->format('Y-m'),
            'description' => $data['description'],
            'amount_minor' => Money::parse($data['amount']),
            'currency' => $current->get()->currency,
            'due_date' => $due,
            'status' => ChargeStatus::Open,
            'generated_at' => now(),
        ]);

        app(PaymentService::class)->applyCredit($unit);

        return redirect()->route('tenant.charges.index', ['period' => $due->format('Y-m')])->with('success', __('fees.charge_added'));
    }

    public function void(Request $request, Charge $charge): RedirectResponse
    {
        Gate::authorize('charges.generate');

        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        if ($charge->paid_minor > 0) {
            return back()->with('error', __('fees.cannot_void_paid'));
        }

        $charge->update(['status' => ChargeStatus::Void, 'void_reason' => $data['reason']]);

        return back()->with('success', __('fees.charge_voided'));
    }

    /** @return array<string, mixed> */
    private function present(Charge $c): array
    {
        return [
            'id' => $c->id,
            'period' => $c->period,
            'unit_id' => $c->unit_id,
            'unit' => $c->unit->label(),
            'description' => $c->description,
            'amount' => Money::format($c->amount_minor),
            'paid' => Money::format($c->paid_minor),
            'outstanding' => Money::format($c->outstandingMinor()),
            'due_date' => $c->due_date->toDateString(),
            'status' => $c->status->value,
            'status_label' => $c->status->label(),
            'overdue' => in_array($c->status, [ChargeStatus::Open, ChargeStatus::Partial], true) && $c->due_date->isPast(),
        ];
    }
}
