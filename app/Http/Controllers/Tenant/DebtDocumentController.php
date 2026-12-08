<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Debts\DebtStatementService;
use App\Enums\ChargeStatus;
use App\Enums\OfficerPosition;
use App\Http\Controllers\Controller;
use App\Models\BuildingOfficer;
use App\Models\Charge;
use App\Models\DebtStatement;
use App\Models\Unit;
use App\Tenancy\CurrentTenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** Debt papers: the document for the presence or absence of debts (ЗУЕС чл. 23, ал. 1, т. 12) and a draft application for an order for execution (чл. 38, ал. 2). */
class DebtDocumentController extends Controller
{
    public function __construct(private CurrentTenant $current) {}

    /** Issue the document: it gets a number and is kept as issued. */
    public function issue(Request $request, Unit $unit, DebtStatementService $service): RedirectResponse
    {
        Gate::authorize('charges.view');

        $data = $request->validate(['requested_by' => ['nullable', 'string', 'max:255']]);
        $statement = $service->issue($unit, $data['requested_by'] ?? null, $request->user());

        return back()->with('success', __('debts.issued', ['number' => $statement->number]));
    }

    public function download(DebtStatement $statement): Response
    {
        Gate::authorize('charges.view');

        $statement->load(['unit.building', 'unit.type:id,name', 'unit.entrance:id,name', 'unit.ownerships.person:id,name']);

        return Pdf::loadView('debts.statement', ['statement' => $statement, 'tenant' => $this->current->get(), 'signer' => $this->signer($statement->unit)])
            ->setPaper('a4')->download('debts-'.$statement->number.'.pdf');
    }

    /** A draft of the application for an order for execution (чл. 410, ал. 1, т. 1 ГПК, with ЗУЕС чл. 38, ал. 2) for what the unit owes and is overdue. */
    public function application(Unit $unit): Response
    {
        Gate::authorize('charges.view');

        $unit->load(['building', 'type:id,name', 'entrance:id,name', 'ownerships.person:id,name,address']);
        $charges = Charge::where('unit_id', $unit->id)->whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])->whereDate('due_date', '<', today())
            ->with('schedule:id,name,decision_ref')->orderBy('due_date')->get()->filter(fn (Charge $c) => $c->outstandingMinor() > 0)->values();

        abort_if($charges->isEmpty(), 404);

        return Pdf::loadView('debts.application', [
            'unit' => $unit, 'charges' => $charges, 'tenant' => $this->current->get(), 'signer' => $this->signer($unit),
            'owners' => $unit->ownerships->filter->isActive()->map(fn ($o) => $o->person)->unique('id')->values(),
            'total' => $charges->sum(fn (Charge $c) => $c->outstandingMinor()),
            'decisions' => $charges->map(fn (Charge $c) => $c->schedule?->decision_ref)->filter()->unique()->values(),
            'withoutDecision' => $charges->filter(fn (Charge $c) => blank($c->schedule?->decision_ref))->count(),
        ])->setPaper('a4')->download('order-for-execution-'.$unit->number.'.pdf');
    }

    /** Who signs: the chair of the board or the manager now in office, if the building has one entered. */
    private function signer(Unit $unit): ?BuildingOfficer
    {
        $order = [OfficerPosition::Chairman, OfficerPosition::Manager, OfficerPosition::HouseManager];

        return BuildingOfficer::where('building_id', $unit->building_id)->whereIn('position', array_map(fn ($p) => $p->value, $order))->with('person:id,name,phone')->get()
            ->filter(fn ($o) => ($o->valid_from === null || $o->valid_from->lte(today())) && ($o->valid_to === null || $o->valid_to->gte(today())))
            ->sortBy(fn ($o) => array_search($o->position, $order, true))->first();
    }
}
