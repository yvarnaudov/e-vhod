<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Portal\PersonLinker;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Entitlements\PortalSeats;
use App\Enums\MembershipStatus;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Invitation;
use App\Models\Person;
use App\Models\Role;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Services\MemberInviter;
use App\Services\MembershipGuard;
use App\Support\SafeMail;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class MemberController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('members.manage');

        $people = Person::whereNotNull('user_id')->pluck('name', 'user_id');

        return Inertia::render('Tenant/Members/Index', [
            'can_create_person' => request()->user()->can('persons.manage'),
            'members' => TenantMembership::with(['user:id,name,email,two_factor_secret,two_factor_confirmed_at', 'role:id,name', 'buildingLinks:id,membership_id,building_id'])
                ->get()
                ->sortBy(fn ($m) => $m->user->name)
                ->map(fn ($m) => [
                    'id' => $m->id,
                    'person' => $people[$m->user_id] ?? null,
                    'name' => $m->user->name,
                    'email' => $m->user->email,
                    'role_id' => $m->role_id,
                    'role' => $m->role->name,
                    'status' => $m->status->value,
                    'status_label' => $m->status->label(),
                    'restricted' => $m->restricted,
                    'two_factor' => $m->user->hasTwoFactor(),
                    'building_ids' => $m->buildingLinks->pluck('building_id')->values(),
                ])->values(),
            'invitations' => Invitation::whereNull('accepted_at')->with('role:id,name')->latest()->get()
                ->map(fn ($i) => [
                    'id' => $i->id,
                    'email' => $i->email,
                    'role' => $i->role->name,
                    'expired' => $i->expires_at->isPast(),
                    'expires_at' => $i->expires_at->toDateString(),
                    'restricted' => $i->restricted,
                    'building_ids' => $i->building_ids ?? [],
                ]),
            'roles' => Role::orderBy('name')->get(['id', 'name']),
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * The building scope from the request: null = every building, a list = only those (at least one).
     *
     * @return list<string>|null
     */
    private function scopeFrom(Request $request): ?array
    {
        $request->validate([
            'restricted' => ['sometimes', 'boolean'],
            'building_ids' => [Rule::requiredIf(fn () => $request->boolean('restricted')), 'nullable', 'array', 'min:1'],
            'building_ids.*' => ['uuid', TenantRule::exists('buildings', true)],
        ]);

        return $request->boolean('restricted') ? array_values(array_unique($request->input('building_ids', []))) : null;
    }

    public function invite(Request $request, CurrentTenant $current, MemberInviter $inviter): RedirectResponse
    {
        Gate::authorize('members.manage');

        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'role_id' => ['required', Rule::exists('roles', 'id')->where('tenant_id', $current->id())],
        ]);

        $email = mb_strtolower($data['email']);
        $sent = $inviter->invite($email, Role::findOrFail($data['role_id']), $request->user(), 'role_id', buildingIds: $this->scopeFrom($request));

        return $this->invitedResponse($sent, $email);
    }

    public function resend(Request $request, Invitation $invitation, CurrentTenant $current): RedirectResponse
    {
        Gate::authorize('members.manage');

        $fresh = Invitation::issue($invitation->email, $invitation->role, $request->user(), $invitation->restricted ? $invitation->building_ids : null);

        $sent = SafeMail::to($fresh->email, new InvitationNotification($fresh, $current->get()->name, $request->user()->name));

        return $this->invitedResponse($sent, $fresh->email);
    }

    public function revoke(Invitation $invitation): RedirectResponse
    {
        Gate::authorize('members.manage');

        $invitation->delete();

        return back()->with('success', __('members.invitation_revoked'));
    }

    public function update(Request $request, TenantMembership $membership, MembershipGuard $guard, CurrentTenant $current): RedirectResponse
    {
        Gate::authorize('members.manage');

        $data = $request->validate([
            'role_id' => ['required', Rule::exists('roles', 'id')->where('tenant_id', $current->id())],
            'status' => ['required', Rule::in([MembershipStatus::Active->value, MembershipStatus::Disabled->value])],
        ]);

        // The scope is only touched when the request carries it (a plain role/status change keeps it).
        $changesScope = $request->has('restricted');
        $buildingIds = $changesScope ? $this->scopeFrom($request) : null;
        $membership->load('role.permissions');

        $newRole = Role::findOrFail($data['role_id']);
        if (PortalSeats::isPortal($newRole) && $data['status'] === MembershipStatus::Active->value) {
            $entitlements = Entitlements::current();
            $entitlements->ensureAllows(Entitlement::PORTAL, 'membership');

            $alreadyCounted = $membership->status === MembershipStatus::Active && PortalSeats::isPortal($membership->role);
            if (! $alreadyCounted) {
                $entitlements->ensureCanAdd(Entitlement::MAX_PORTAL_USERS, PortalSeats::used(), 'membership');
            }
        }

        $losesAccess = $data['status'] !== MembershipStatus::Active->value || $data['role_id'] !== $membership->role_id
            || ($changesScope && $buildingIds !== null && ! $membership->restricted);
        if ($losesAccess) {
            $guard->ensureNotLastManager($membership);
        }

        $membership->update($data);
        if ($changesScope) {
            $membership->applyBuildingScope($buildingIds);
        }

        return back()->with('success', __('members.updated'));
    }

    /** Makes (or finds) the person record of a member, so they can be added as an owner or a resident and the portal knows whose units they are. */
    public function createPerson(TenantMembership $membership, PersonLinker $linker): RedirectResponse
    {
        Gate::authorize('members.manage');
        Gate::authorize('persons.manage');

        $linker->personForUser($membership->user);

        return back()->with('success', __('members.person_created'));
    }

    public function destroy(TenantMembership $membership, MembershipGuard $guard): RedirectResponse
    {
        Gate::authorize('members.manage');

        $membership->load('role.permissions');
        $guard->ensureNotLastManager($membership);

        $membership->delete();

        return back()->with('success', __('members.removed'));
    }

    /** The invitation exists either way; if the mail could not be sent the user is told to resend it later. */
    private function invitedResponse(bool $mailSent, string $email): RedirectResponse
    {
        return $mailSent
            ? back()->with('success', __('members.invited', ['email' => $email]))
            : back()->with('warning', __('members.invited_mail_failed', ['email' => $email]));
    }
}
