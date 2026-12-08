<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Tenancy\BuildingAccess;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The building switcher: remembers which building the member works in until they pick another. There is always one. */
class ActiveBuildingController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['required', 'uuid'],
            // `here` stays on the list that was open; `dashboard` is for a page about one record, which may belong to another building.
            'to' => ['nullable', 'in:here,dashboard'],
        ]);

        $access = app(BuildingAccess::class);
        $id = $data['building_id'];

        // Judged against what the member may see, not against the building that is active right now.
        abort_if(! $access->unfocused(fn () => Building::whereKey($id)->exists()), 404);

        $request->session()->put(BuildingAccess::sessionKey(app(CurrentTenant::class)->id()), $id);

        return self::redirectAfterSwitch($request, $data['to'] ?? 'here');
    }

    /** Back to the list that was open (without the old building's filters and page), or to the dashboard when the page was about one record. */
    public static function redirectAfterSwitch(Request $request, string $to = 'here'): RedirectResponse
    {
        $previous = url()->previous();
        $sameHost = parse_url($previous, PHP_URL_HOST) === $request->getHost();

        if ($to === 'dashboard' || ! $sameHost) {
            return redirect()->route('tenant.dashboard');
        }

        return redirect()->to(strtok($previous, '?'));
    }
}
