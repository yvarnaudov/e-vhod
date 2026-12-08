<?php

namespace App\Http\Middleware;

use App\Enums\TenantStatus;
use App\Models\Building;
use App\Models\Tenant;
use App\Tenancy\BuildingAccess;
use App\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves /t/{tenant} (slug), verifies the user's membership, sets the current tenant
 * and makes `route()` fill the {tenant} parameter automatically.
 */
class IdentifyTenant
{
    public function __construct(private CurrentTenant $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = (string) $request->route('tenant');
        $tenant = Tenant::where('slug', $slug)->first();

        // 404 for both unknown tenants and tenants the user is not a member of: no existence leak.
        abort_if($tenant === null, 404);

        $user = $request->user();
        abort_if($user === null || ! $user->belongsToTenant($tenant), 404);

        if ($tenant->status === TenantStatus::Suspended) {
            abort(403, __('tenant.suspended'));
        }

        $this->enter($request, $tenant);

        if ($user->last_tenant_id !== $tenant->getKey()) {
            $user->forceFill(['last_tenant_id' => $tenant->getKey()])->saveQuietly();
        }

        return $next($request);
    }

    /** Makes the tenant the context of this request: its building limits, the chosen building and the route() defaults. */
    public function enter(Request $request, Tenant $tenant): void
    {
        $user = $request->user();
        $this->current->set($tenant);
        $access = app(BuildingAccess::class);
        $access->restrictTo($user->membershipFor($tenant)->scopedBuildingIds());

        // The building chosen in the switcher narrows every list further; a building that was deleted or taken away since is dropped.
        $access->focusOn(null); // set on every request, never inherited from an earlier one

        // Staff always work in one building. The choice lives in the session; until there is a valid one it is the first building of the
        // list (the switcher's order), so a single building is simply selected. Owners and residents are not narrowed: they see all their homes.
        if ($user->permissionKeysIn($tenant)->isNotEmpty()) {
            $key = BuildingAccess::sessionKey($tenant->getKey());
            $chosen = $request->hasSession() ? $request->session()->get($key) : null;

            if (! $chosen || ! Building::whereKey($chosen)->exists()) {
                $chosen = config('buildings.require_active') ? Building::orderBy('name')->value('id') : null;
                $request->hasSession() && ($chosen ? $request->session()->put($key, $chosen) : $request->session()->forget($key));
            }

            $access->focusOn($chosen);
        }
        URL::defaults(['tenant' => $tenant->slug]);
        $request->route()?->forgetParameter('tenant');
        $request->attributes->set('tenant', $tenant);
    }
}
