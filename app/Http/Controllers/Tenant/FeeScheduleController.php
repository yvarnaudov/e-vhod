<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Fees\ChargeDigest;
use App\Domain\Fees\ChargeGenerator;
use App\Domain\Fees\RepairFundMinimum;
use App\Enums\AppliesTo;
use App\Enums\CalcMethod;
use App\Enums\FeeKind;
use App\Enums\Frequency;
use App\Http\Controllers\Controller;
use App\Http\Requests\FeeScheduleRequest;
use App\Models\Building;
use App\Models\Entrance;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Unit;
use App\Models\UnitType;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class FeeScheduleController extends Controller
{
    public function __construct(private ChargeGenerator $generator) {}

    private function authorizeView(): void
    {
        abort_unless(Gate::any(['fees.manage', 'charges.view']), 403);
    }

    public function index(): Response
    {
        $this->authorizeView();

        return Inertia::render('Tenant/Fees/Index', [
            'schedules' => FeeSchedule::with('building:id,name')->orderBy('building_id')->orderBy('name')->get()->map(fn (FeeSchedule $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'building' => $s->building->name,
                'method' => $s->calc_method->label(),
                'amount' => Money::format($s->amount_minor),
                'frequency' => $s->frequency->label(),
                'active' => $s->active,
            ]),
            'can' => ['manage' => request()->user()->can('fees.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('fees.manage');

        return Inertia::render('Tenant/Fees/Form', ['schedule' => null, ...$this->formOptions(), 'defaults' => $request->only('building')]);
    }

    public function store(FeeScheduleRequest $request): RedirectResponse
    {
        $schedule = FeeSchedule::create($request->attributesForModel());

        return $this->warnIfBelowMinimum(redirect()->route('tenant.fee-schedules.show', ['fee_schedule' => $schedule->id])->with('success', __('fees.created')), $schedule);
    }

    public function show(Request $request, FeeSchedule $feeSchedule): Response
    {
        $this->authorizeView();

        $period = $request->query('period', now()->format('Y-m'));
        abort_unless(ChargeGenerator::isValidPeriod($period), 404);

        $feeSchedule->load('building:id,name', 'fund:id,name');
        $isDue = $this->generator->isDue($feeSchedule, $period);
        $rows = $isDue ? $this->generator->preview($feeSchedule, $period) : [];

        return Inertia::render('Tenant/Fees/Show', [
            'schedule' => $this->present($feeSchedule),
            'period' => $period,
            'is_due' => $isDue,
            'due_date' => $isDue ? $this->generator->dueDate($feeSchedule, $period)->toDateString() : null,
            'rows' => collect($rows)->map(fn ($r) => [
                'unit_id' => $r['unit']->id,
                'label' => $r['unit']->label(),
                'residents' => $r['residents'],
                'heads' => $r['heads'],
                'amount' => Money::format($r['amount_minor']),
            ])->values(),
            'total' => Money::format(array_sum(array_column($rows, 'amount_minor'))),
            'below_minimum' => $isDue ? $this->minimumCheck($feeSchedule, $period) : null,
            'existing' => $feeSchedule->charges()->where('period', $period)->count(),
            'can' => [
                'manage' => $request->user()->can('fees.manage'),
                'generate' => $request->user()->can('charges.generate'),
            ],
        ]);
    }

    public function edit(FeeSchedule $feeSchedule): Response
    {
        Gate::authorize('fees.manage');

        return Inertia::render('Tenant/Fees/Form', ['schedule' => $this->present($feeSchedule), ...$this->formOptions(), 'defaults' => []]);
    }

    public function update(FeeScheduleRequest $request, FeeSchedule $feeSchedule): RedirectResponse
    {
        // Charges already generated keep their snapshot amounts; only future generations use the new settings.
        $feeSchedule->update($request->attributesForModel());

        return $this->warnIfBelowMinimum(redirect()->route('tenant.fee-schedules.show', ['fee_schedule' => $feeSchedule->id])->with('success', __('fees.updated')), $feeSchedule->refresh());
    }

    public function destroy(FeeSchedule $feeSchedule): RedirectResponse
    {
        Gate::authorize('fees.manage');

        $feeSchedule->delete(); // existing charges stay (fee_schedule_id becomes null)

        return redirect()->route('tenant.fee-schedules.index')->with('success', __('fees.deleted'));
    }

    /** Per-unit amounts for an UNSAVED schedule, so the form can show the distribution before saving. */
    public function preview(FeeScheduleRequest $request): JsonResponse
    {
        $period = $request->input('period', now()->format('Y-m'));
        abort_unless(ChargeGenerator::isValidPeriod($period), 422);

        $schedule = new FeeSchedule($request->attributesForModel());
        $rows = $this->generator->preview($schedule, $period);

        return response()->json([
            'below_minimum' => $this->minimumCheck($schedule, $period),
            'rows' => collect($rows)->map(fn ($r) => [
                'unit_id' => $r['unit']->id, 'label' => $r['unit']->label(), 'residents' => $r['residents'], 'heads' => $r['heads'], 'amount' => Money::format($r['amount_minor']),
            ])->values(),
            'total' => Money::format(array_sum(array_column($rows, 'amount_minor'))),
        ]);
    }

    public function generate(Request $request, FeeSchedule $feeSchedule): RedirectResponse
    {
        Gate::authorize('charges.generate');

        $period = (string) $request->input('period');
        abort_unless(ChargeGenerator::isValidPeriod($period), 422);

        if (! $this->generator->isDue($feeSchedule, $period)) {
            return back()->with('error', __('fees.not_due'));
        }

        $result = $this->generator->generate($feeSchedule, $period);
        app(ChargeDigest::class)->send();

        return back()->with('success', __('fees.generated', $result));
    }

    /** The units whose share of a repair-fund fee is under 1 % of the minimum wage (чл. 50, ал. 2, т. 1), ready for the screen; null when all is well or not checked. */
    private function minimumCheck(FeeSchedule $schedule, string $period): ?array
    {
        $check = RepairFundMinimum::check($schedule, $period, $this->generator);

        return $check === null ? null : ['minimum' => Money::format($check['minimum_minor']), 'count' => $check['count'], 'units' => $check['units']];
    }

    private function warnIfBelowMinimum(RedirectResponse $redirect, FeeSchedule $schedule): RedirectResponse
    {
        $check = RepairFundMinimum::check($schedule, now()->format('Y-m'), $this->generator);

        return $check === null ? $redirect : $redirect->with('warning', __('fees.below_minimum', ['count' => $check['count'], 'minimum' => Money::format($check['minimum_minor'])]));
    }

    /** @return array<string, mixed> */
    private function present(FeeSchedule $s): array
    {
        return [
            'id' => $s->id,
            'building_id' => $s->building_id,
            'building' => $s->relationLoaded('building') ? $s->building->only(['id', 'name']) : null,
            'fund_id' => $s->fund_id,
            'fund' => $s->relationLoaded('fund') ? $s->fund->only(['id', 'name']) : null,
            'name' => $s->name,
            'kind' => $s->kind->value,
            'calc_method' => $s->calc_method->value,
            'calc_method_label' => $s->calc_method->label(),
            'amount' => Money::format($s->amount_minor),
            'frequency' => $s->frequency->value,
            'frequency_label' => $s->frequency->label(),
            'starts_on' => $s->starts_on->toDateString(),
            'ends_on' => $s->ends_on?->toDateString(),
            'due_day' => $s->due_day,
            'applies_to' => $s->applies_to->value,
            'applies_to_label' => $s->applies_to->label(),
            'target_ids' => $s->target_ids ?? [],
            'active' => $s->active,
            'notes' => $s->notes,
            'decision_ref' => $s->decision_ref,
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        $options = fn (string $enum) => collect($enum::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()])->values();

        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'funds' => Fund::orderBy('name')->get(['id', 'name', 'building_id']),
            'unit_types' => UnitType::orderBy('name')->get(['id', 'name']),
            'entrances' => Entrance::orderBy('name')->get(['id', 'name', 'building_id']),
            'units' => Unit::with(['type:id,name', 'entrance:id,name'])->orderByRaw('CAST(number AS UNSIGNED)')->get()
                ->map(fn (Unit $u) => ['id' => $u->id, 'building_id' => $u->building_id, 'label' => $u->label()]),
            'kinds' => $options(FeeKind::class),
            'methods' => $options(CalcMethod::class)->map(fn ($m) => $m + ['split' => CalcMethod::from($m['value'])->isSplit(), 'per_person' => CalcMethod::from($m['value'])->isPerPerson()]),
            // Which methods the law allows per kind of fee, and for which of them a decision of the assembly is needed (ЗУЕС чл. 51, ал. 9).
            'allowed_methods' => collect(FeeKind::cases())->mapWithKeys(fn (FeeKind $k) => [$k->value => array_map(fn (CalcMethod $m) => $m->value, $k->allowedMethods())]),
            'decision_methods' => collect(FeeKind::cases())->mapWithKeys(fn (FeeKind $k) => [$k->value => collect($k->allowedMethods())->filter(fn (CalcMethod $m) => $k->requiresDecision($m))->map->value->values()]),
            'frequencies' => $options(Frequency::class),
            'applies' => $options(AppliesTo::class),
        ];
    }
}
