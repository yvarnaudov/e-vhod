<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Assemblies\AssemblyService;
use App\Domain\Compliance\BoardRegistration;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** The sheet for the board's entry in the register of the етажна собственост (ЗУЕС чл. 47е); the data itself is saved with the building (BuildingEditor). */
class BuildingRegistryController extends Controller
{
    /**
     * Everything for the municipality in one file: the covering notice, the sheet and the protocol of the election to certify «Вярно с оригинала».
     * The protocol is the latest closed meeting made from the «Избор на управителен съвет» agenda; without one the package still comes, with the line to attach it.
     */
    public function package(Building $building, CurrentTenant $current, AssemblyService $assemblies): Response
    {
        Gate::authorize('buildings.view');

        $registration = BoardRegistration::for($building);
        $assembly = $registration['election'];

        return Pdf::loadView('buildings.registry-package', [
            'building' => $building, 'tenant' => $current->get(), 'registration' => $registration,
            'repairFund' => Money::format($registration['repair_fund_minor']),
            ...($assembly ? $assemblies->documentData($assembly, copy: true) : ['assembly' => null]),
        ])->setPaper('a4')->download('registry-package-'.Str::slug($building->name, '-', 'bg').'.pdf');
    }

    /** What to hand in at the municipality, printed from what the system holds. */
    public function sheet(Building $building, CurrentTenant $current): Response
    {
        Gate::authorize('buildings.view');

        $registration = BoardRegistration::for($building);

        return Pdf::loadView('buildings.registry-sheet', [
            'building' => $building, 'tenant' => $current->get(), 'registration' => $registration,
            'repairFund' => Money::format($registration['repair_fund_minor']),
        ])->setPaper('a4')->download('registry-'.Str::slug($building->name, '-', 'bg').'.pdf');
    }
}
