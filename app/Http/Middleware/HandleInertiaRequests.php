<?php

namespace App\Http\Middleware;

use App\Domain\Buildings\BuildingEditor;
use App\Domain\Portal\PortalAccess;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Enums\MembershipStatus;
use App\Models\Building;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Passkeys;
use App\Tenancy\BuildingAccess;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $user = $request->user();
        $tenant = app(CurrentTenant::class)->get()?->loadMissing('plan');

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? $user->only(['id', 'name', 'email', 'phone', 'locale', 'email_verified_at', 'is_platform_admin']) : null,
                'tenant' => $tenant ? $tenant->only(['id', 'name', 'slug', 'currency']) : null,
                // Show the portal menu to users with a linked person record (owners/residents) when the plan has the portal; to staff
                // only while the building chosen in the switcher holds one of their homes (there is nothing to show them otherwise).
                'portal' => ($user && $tenant && Entitlements::current()->allows(Entitlement::PORTAL)) ? $this->portalMenu($user, $tenant) : false,
                'can' => ($user && $tenant)
                    ? $user->permissionKeysIn($tenant)->values()
                    : [],
                // The user's role in the open organization (its name, as the organization calls it), shown in the account menu.
                'role' => fn () => ($user && $tenant) ? $user->membershipFor($tenant)?->role?->name : null,
                // How many organizations the user works in: the account menu links to the list only when there is more than one to choose.
                'organizations' => fn () => $user ? $user->memberships()->where('status', MembershipStatus::Active)->count() : 0,
            ],
            // Ziggy defaults must follow Inertia navigations (the @routes payload is only rendered on full page loads).
            'routeDefaults' => $tenant ? ['tenant' => $tenant->slug] : (object) [],
            // Unread bell entries of the current organization (the Notifications page has its own `notifications` prop).
            'unreadNotifications' => fn () => ($user && $tenant) ? $user->unreadNotifications()->where('data->tenant_id', $tenant->getKey())->count() : 0,
            // Unread announcements for owners/residents (the portal's "Съобщения" badge); 0 for everybody else.
            'unreadAnnouncements' => fn () => ($user && $tenant && Entitlements::current()->allows(Entitlement::PORTAL) && PortalAccess::for($user)->hasPerson()) ? PortalAccess::for($user)->unreadAnnouncements() : 0,
            // The building switcher: what the member may choose from (their limits apply, the active building does not) and what is active now.
            'buildingSwitcher' => fn () => ($user && $tenant) ? $this->buildingSwitcher($user, $tenant) : null,
            // The buildings an owner or resident lives in (their units'), named in the top bar; staff have the switcher instead.
            'portalBuildings' => fn () => ($user && $tenant && Entitlements::current()->allows(Entitlement::PORTAL) && $user->permissionKeysIn($tenant)->isEmpty())
                ? PortalAccess::for($user)->units()->map(fn ($row) => $row['unit']->building->name)->unique()->values()->all()
                : [],
            // The unit types tab of the building modal: only fetched when the tab is opened (a partial reload asks for `unitTypes`).
            'unitTypes' => Inertia::optional(fn () => ($user && $tenant && $user->can('units.manage')) ? BuildingEditor::unitTypeOverview() : []),
            'plan' => $tenant ? ['code' => $tenant->plan?->code, 'name' => $tenant->plan?->name] : null,
            'entitlements' => $tenant ? Entitlements::current()->all() : null,
            // Parts of the app switched off for everyone, whatever the plan (config/buildings.php).
            'features' => ['passport' => (bool) config('buildings.passport')],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
            ],
            'impersonating' => $request->hasSession() && $request->session()->has('impersonator_id'),
            // Just signed in with the password: the page asks the password manager to save a passkey on its own (once, see Passkeys).
            'passkeyOffer' => fn () => $user && $request->hasSession() && ! $request->session()->has('impersonator_id') && Passkeys::offered($user, $request->session()),
            'locale' => app()->getLocale(),
            'translations' => fn () => $this->translations(),
        ];
    }

    /** Owners and residents always have the portal (it is all they have); staff only while the chosen building holds one of their homes. */
    private function portalMenu(User $user, Tenant $tenant): bool
    {
        $access = PortalAccess::for($user);

        if (! $access->hasPerson()) {
            return false;
        }

        return $user->permissionKeysIn($tenant)->isEmpty() || $access->units()->isNotEmpty();
    }

    /**
     * The building switcher: what the member may choose from (their limits apply, the active building does not), what is active now and
     * whether they may add or edit buildings from it. Only members with rights in the organization get the list (owners and residents do not).
     *
     * @return array<string, mixed>
     */
    private function buildingSwitcher(User $user, Tenant $tenant): array
    {
        $access = app(BuildingAccess::class);
        $staff = $user->permissionKeysIn($tenant)->isNotEmpty();
        $manage = $staff && $user->can('buildings.manage');
        $columns = $manage ? ['id', 'name', 'address', 'city', 'postal_code', 'notes'] : ['id', 'name', 'address'];

        $options = $staff ? $access->unfocused(fn () => Building::orderBy('name')->get($columns)) : collect();

        // Adding is for members who are not limited to some buildings, and stops at the plan's limit.
        $count = $access->lifted(fn () => Building::count());
        $roomLeft = Entitlements::current()->canAdd(Entitlement::MAX_BUILDINGS, $count);
        $mayAdd = $manage && ! $access->isRestricted();

        return [
            'active' => $access->chosen(),
            'options' => $options,
            'can' => ['manage' => $manage, 'add' => $mayAdd && $roomLeft, 'unit_types' => $staff && $user->can('units.manage')],
            'limit_message' => $mayAdd && ! $roomLeft
                ? __('entitlements.limit_reached', ['limit' => Entitlement::label(Entitlement::MAX_BUILDINGS), 'max' => Entitlements::current()->limit(Entitlement::MAX_BUILDINGS)])
                : null,
        ];
    }

    /** UI strings from lang/{locale}/ui.php, shared with the Vue helper `t()`. */
    private function translations(): array
    {
        $file = lang_path(app()->getLocale().'/ui.php');

        return File::exists($file) ? require $file : [];
    }
}
