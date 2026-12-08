<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\FundKind;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Document;
use App\Models\Expense;
use App\Models\PassportMeasure;
use App\Models\TechnicalPassport;
use App\Support\Money;
use App\Tenancy\BuildingAccess;
use App\Tenancy\TenantRule;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The technical passport of a building and the measures it sets (ЗУЕС чл. 52–53), tied to the fund «Ремонт и обновяване» (чл. 50, ал. 4, т. 2). */
class PassportController extends Controller implements HasMiddleware
{
    /** Hidden for now (config buildings.passport): every page of it answers 404, while the routes stay named so links still build. */
    public static function middleware(): array
    {
        return [fn (Request $request, Closure $next) => config('buildings.passport') ? $next($request) : abort(404)];
    }

    /** The menu goes here: the passport of the building the member is working in. */
    public function index(): RedirectResponse
    {
        Gate::authorize('buildings.view');

        $id = app(BuildingAccess::class)->chosen() ?? Building::orderBy('name')->value('id');
        abort_if($id === null, 404);

        return redirect()->route('tenant.passport.show', ['building' => $id]);
    }

    public function show(Request $request, Building $building): Response
    {
        Gate::authorize('buildings.view');

        $passport = TechnicalPassport::where('building_id', $building->id)->first();
        $measures = $passport?->measures()->with('expense:id,incurred_on,amount_minor,category_id', 'expense.category:id,name')->get() ?? collect();
        $open = $measures->where('status', PassportMeasure::OPEN);
        $repair = $building->funds()->where('kind', FundKind::Repair)->first();
        $due = $passport?->decisionDueOn();

        return Inertia::render('Tenant/Passport/Show', [
            'building' => $building->only(['id', 'name']),
            'passport' => $passport ? [
                ...$passport->only(['id', 'issued_by', 'number', 'decision_ref', 'notes']),
                'issued_on' => $passport->issued_on?->toDateString(),
                'decision_due' => $due?->toDateString(),
                'decision_state' => $passport->needsDecision() ? ($due->lt(today()) ? 'overdue' : 'due') : null,
            ] : null,
            'measures' => $measures->map(fn (PassportMeasure $m) => [
                'id' => $m->id, 'description' => $m->description, 'deadline' => $m->deadline?->toDateString(), 'status' => $m->status, 'done_on' => $m->done_on?->toDateString(),
                'cost' => $m->estimated_cost_minor === null ? null : Money::format($m->estimated_cost_minor), 'notes' => $m->notes,
                'expense_id' => $m->expense_id,
                'expense' => $m->expense ? $m->expense->incurred_on->format('d.m.Y').' — '.($m->expense->category?->name ?? '').' — '.Money::format($m->expense->amount_minor) : null,
                'overdue' => $m->isOpen() && $m->deadline !== null && $m->deadline->isPast(),
            ])->values(),
            'open_cost' => Money::format((int) $open->sum('estimated_cost_minor')),
            'open_cost_unknown' => $open->whereNull('estimated_cost_minor')->count(),
            'repair_fund' => $repair ? ['id' => $repair->id, 'balance' => Money::format($repair->balanceMinor())] : null,
            'documents' => $passport ? Document::attachedTo('passport', $passport->id)->latest()->get()->map(fn (Document $d) => [
                'id' => $d->id, 'name' => $d->name, 'size' => $d->sizeLabel(), 'created_at' => $d->created_at->format('d.m.Y'),
            ])->values() : [],
            'expenses' => Expense::where('building_id', $building->id)->with('category:id,name')->orderByDesc('incurred_on')->limit(60)->get()->map(fn (Expense $e) => [
                'id' => $e->id, 'label' => $e->incurred_on->format('d.m.Y').' — '.($e->category?->name ?? '').' — '.Money::format($e->amount_minor),
            ])->values(),
            'currency' => $building->tenant()->value('currency') ?? 'EUR',
            'can' => ['manage' => $request->user()->can('buildings.manage'), 'documents' => $request->user()->can('documents.manage')],
        ]);
    }

    /** The passport itself: when and by whom it was made, and the decision of the assembly on its measures. */
    public function update(Request $request, Building $building): RedirectResponse
    {
        Gate::authorize('buildings.manage');

        $data = $request->validate([
            'issued_on' => ['nullable', 'date', 'before_or_equal:today'],
            'issued_by' => ['nullable', 'string', 'max:255'],
            'number' => ['nullable', 'string', 'max:100'],
            'decision_ref' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $passport = TechnicalPassport::firstOrNew(['building_id' => $building->id]);
        // a new issue date or decision starts the reminders again
        $passport->fill($data + ['reminded_for' => ($passport->issued_on?->toDateString() === ($data['issued_on'] ?? null)) ? $passport->reminded_for : null])->save();

        return back()->with('success', __('passport.saved'));
    }

    public function storeMeasure(Request $request, Building $building): RedirectResponse
    {
        Gate::authorize('buildings.manage');

        $passport = TechnicalPassport::firstOrCreate(['building_id' => $building->id]);
        $passport->measures()->create($this->measureData($request, $building) + ['building_id' => $building->id]);

        return back()->with('success', __('passport.measure_saved'));
    }

    public function updateMeasure(Request $request, PassportMeasure $measure): RedirectResponse
    {
        Gate::authorize('buildings.manage');

        $data = $this->measureData($request, $measure->building);
        // a new deadline starts the reminders again
        $measure->update($data + ['reminded_for' => $measure->deadline?->toDateString() === ($data['deadline'] ?? null) ? $measure->reminded_for : null]);

        return back()->with('success', __('passport.measure_saved'));
    }

    public function destroyMeasure(PassportMeasure $measure): RedirectResponse
    {
        Gate::authorize('buildings.manage');

        $measure->delete();

        return back()->with('success', __('passport.measure_deleted'));
    }

    /** @return array<string, mixed> */
    private function measureData(Request $request, Building $building): array
    {
        $data = $request->validate([
            'description' => ['required', 'string', 'max:2000'],
            'deadline' => ['nullable', 'date'],
            'cost' => ['nullable', fn ($a, $v, $fail) => ($v === null || $v === '' || (Money::isValid($v) && Money::parse($v) >= 0)) ?: $fail(__('fees.invalid_amount'))],
            'status' => ['required', Rule::in([PassportMeasure::OPEN, PassportMeasure::DONE])],
            'done_on' => ['nullable', 'date', 'before_or_equal:today'],
            'expense_id' => ['nullable', TenantRule::exists('expenses')],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (filled($data['expense_id'] ?? null) && ! Expense::where('id', $data['expense_id'])->where('building_id', $building->id)->exists()) {
            abort(422, __('passport.expense_building'));
        }

        return [
            'description' => $data['description'], 'deadline' => $data['deadline'] ?? null, 'estimated_cost_minor' => filled($data['cost'] ?? null) ? Money::parse($data['cost']) : null,
            'status' => $data['status'],
            'done_on' => $data['status'] === PassportMeasure::DONE ? ($data['done_on'] ?? today()->toDateString()) : null, // a finished measure has a date
            'expense_id' => $data['expense_id'] ?? null, 'notes' => $data['notes'] ?? null,
        ];
    }
}
