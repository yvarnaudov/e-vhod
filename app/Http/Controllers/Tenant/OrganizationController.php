<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Compliance\ManagerRegistration;
use App\Domain\Portal\BuildingContacts;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Http\Controllers\Controller;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** "About the organization", for every member (the link at the foot of the menu): who runs the building and, for owners and residents, whom to call. */
class OrganizationController extends Controller
{
    public function show(Request $request, CurrentTenant $current): Response
    {
        $tenant = $current->get();
        $user = $request->user();
        $portalOnly = Entitlements::current()->allows(Entitlement::PORTAL) && $user->permissionKeysIn($tenant)->isEmpty();

        return Inertia::render('Tenant/Organization/Show', [
            'organization' => collect($tenant->only(['name', 'legal_name', 'eik', 'vat_number', 'address', 'city', 'phone', 'email']))->filter()->all()
                + ($tenant->is_professional_manager && filled($tenant->manager_register_number) ? ['manager_register' => ManagerRegistration::line($tenant)] : []),
            // Owners and residents are told whom to call in each of their buildings; staff run the buildings and see the details only.
            'contacts' => $portalOnly ? BuildingContacts::for($user) : [],
            'can_edit' => $user->can('tenant.settings.manage'),
        ]);
    }
}
