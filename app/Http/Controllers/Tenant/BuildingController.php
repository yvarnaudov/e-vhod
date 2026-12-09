<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Buildings\BuildingEditor;
use App\Domain\Compliance\BoardRegistration;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Enums\OfficerPosition;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Person;
use App\Tenancy\BuildingAccess;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class BuildingController extends Controller
{
    /** What the building modal's tabs show for one building: its entrances, officers and entry in the register (fetched when the modal opens). */
    public function details(Building $building): JsonResponse
    {
        Gate::authorize('buildings.view');

        $building->load([
            'entrances' => fn ($q) => $q->withCount('units')->orderBy('name'),
            'officers.person:id,name,phone',
        ]);
        $manage = request()->user()->can('buildings.manage');

        return response()->json([
            'entrances' => $building->entrances->map(fn ($e) => [
                'id' => $e->id, 'name' => $e->name, 'floors_count' => $e->floors_count,
                'has_elevator' => $e->has_elevator, 'units_count' => $e->units_count,
            ])->values(),
            'officers' => $building->officers->map(fn ($o) => [
                'id' => $o->id,
                'person' => $o->person->only(['id', 'name', 'phone']),
                'position' => $o->position->value,
                'position_label' => $o->position->label(),
                'valid_from' => $o->valid_from?->toDateString(),
                'valid_to' => $o->valid_to?->toDateString(),
            ])->values(),
            'registry' => (function () use ($building) {
                $r = BoardRegistration::for($building);

                return [
                    'cadastre_id' => $building->cadastre_id, 'bulstat' => $building->bulstat, 'board_email' => $building->board_email, 'registry_code' => $building->registry_code,
                    'registered_on' => $building->registered_on?->toDateString(), 'professional_manager' => $building->professional_manager,
                    'manager_contract_from' => $building->manager_contract_from?->toDateString(), 'manager_contract_to' => $building->manager_contract_to?->toDateString(),
                    'manager_contract_ends_on' => $building->managerContractEndsOn()?->toDateString(),
                    'registry_submitted_on' => $building->registry_submitted_on?->toDateString(), 'registry_submitted_no' => $building->registry_submitted_no,
                    'state' => $r['state'], 'missing' => $r['missing'],
                    'deadline' => $r['deadline']?->format('d.m.Y'), 'deadline_late' => $r['deadline'] !== null && $r['deadline']->lt(today()), 'deadline_kind' => $r['deadline_kind'],
                    // The meeting whose protocol goes to the municipality (closed), or the one being made ready for it.
                    'election' => $r['election'] ? ['id' => $r['election']->id, 'date' => $r['election']->scheduled_at->format('d.m.Y')] : null,
                    'planned' => ($p = BoardRegistration::planned($building)) ? ['id' => $p->id, 'date' => $p->scheduled_at->format('d.m.Y'), 'status_label' => $p->status->label()] : null,
                    'can_assemblies' => request()->user()->can('assemblies.manage') && Entitlements::current()->allows(Entitlement::ASSEMBLIES),
                ];
            })(),
            'positions' => collect(OfficerPosition::cases())->map(fn ($p) => ['value' => $p->value, 'label' => $p->label()])->values(),
            'persons' => $manage ? Person::orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    /** A new building from the modal: its basic data, and the organization's kinds of unit if they were changed there too. */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('buildings.manage');

        if (! Entitlements::current()->canAdd(Entitlement::MAX_BUILDINGS, Building::count())) {
            return back()->with('error', $this->limitMessage());
        }

        $building = (new BuildingEditor($request->user()))->save(null, $request->except('to'));

        // The member stays where they were and starts working in the new building.
        $request->session()->put(BuildingAccess::sessionKey(app(CurrentTenant::class)->id()), $building->id);

        return ActiveBuildingController::redirectAfterSwitch($request, $request->input('to') === 'dashboard' ? 'dashboard' : 'here')->with('success', __('buildings.created'));
    }

    /** Everything the modal's tabs hold, saved at once (BuildingEditor). */
    public function update(Request $request, Building $building): RedirectResponse
    {
        Gate::authorize('buildings.manage');

        (new BuildingEditor($request->user()))->save($building, $request->all());

        return back()->with('success', __('buildings.updated'));
    }

    public function destroy(Building $building): RedirectResponse
    {
        Gate::authorize('buildings.manage');

        $building->delete();

        return redirect()->route('tenant.dashboard')->with('success', __('buildings.deleted'));
    }

    private function limitMessage(): string
    {
        return __('entitlements.limit_reached', [
            'limit' => Entitlement::label(Entitlement::MAX_BUILDINGS),
            'max' => Entitlements::current()->limit(Entitlement::MAX_BUILDINGS),
        ]);
    }
}
