<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Unit;
use App\Tenancy\CurrentTenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** The declaration for the book of the етажна собственост (ЗУЕС чл. 7, ал. 3), filled in with what the system already knows, to be checked and signed. */
class UnitDeclarationController extends Controller
{
    public function show(Unit $unit, CurrentTenant $current): Response
    {
        Gate::authorize('units.view');

        $unit->load(['building', 'entrance:id,name', 'type:id,name', 'ownerships.person:id,name,email,phone,address', 'occupancies.person:id,name', 'animals', 'absences']);

        return Pdf::loadView('units.declaration', ['unit' => $unit, 'tenant' => $current->get()])
            ->setPaper('a4')->download('declaration-'.Str::slug($unit->label(), '-', 'bg').'.pdf');
    }
}
