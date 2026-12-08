<?php

namespace App\Http\Controllers;

use App\Domain\Portal\PersonLinker;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Entitlements\PortalSeats;
use App\Enums\MembershipStatus;
use App\Models\Building;
use App\Models\Invitation;
use App\Models\TenantMembership;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Public (non-tenant) endpoints for accepting an emailed invitation. */
class InvitationController extends Controller
{
    public function __construct(private CurrentTenant $current) {}

    private function find(string $token): ?Invitation
    {
        return $this->current->withoutTenancy(
            fn () => Invitation::with(['tenant', 'role'])
                ->where('token_hash', Invitation::hash($token))->first()
        );
    }

    public function show(Request $request, string $token): Response|RedirectResponse|\Symfony\Component\HttpFoundation\Response
    {
        $invitation = $this->find($token);

        if (! $invitation || ! $invitation->isPending()) {
            return Inertia::render('Invitations/Show', ['state' => 'invalid'])->toResponse($request)->setStatusCode(410);
        }

        $existingUser = User::where('email', $invitation->email)->first();

        if ($request->user() === null && $existingUser) {
            $request->session()->put('url.intended', $request->fullUrl());

            return redirect()->route('login')->with('status', __('invitations.login_to_accept'));
        }

        $state = match (true) {
            $request->user() === null => 'register',
            $request->user()->email === $invitation->email => 'accept',
            default => 'wrong_user',
        };

        return Inertia::render('Invitations/Show', [
            'state' => $state,
            'token' => $token,
            'email' => $invitation->email,
            'tenant' => $invitation->tenant->name,
            'role' => $invitation->role->name,
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->find($token);

        abort_if(! $invitation || ! $invitation->isPending(), 410);

        // The plan may have changed since the invitation was sent.
        if (PortalSeats::isPortal($invitation->role)) {
            abort_unless(Entitlements::for($invitation->tenant)->allows(Entitlement::PORTAL), 403, __('entitlements.feature_locked', ['feature' => Entitlement::label(Entitlement::PORTAL)]));
        }

        $user = DB::transaction(function () use ($request, $invitation) {
            $user = $request->user();

            if ($user === null) {
                abort_if(User::where('email', $invitation->email)->exists(), 403);

                $data = $request->validate([
                    'name' => ['required', 'string', 'max:255'],
                    'password' => ['required', 'confirmed', Password::defaults()],
                ]);

                // The invitation was delivered to this address, so it counts as verified.
                $user = User::create([...$data, 'email' => $invitation->email]);
                $user->forceFill(['email_verified_at' => now()])->save();
                event(new Registered($user));
            }

            abort_if($user->email !== $invitation->email, 403);

            $this->current->run($invitation->tenant, function () use ($user, $invitation) {
                $membership = TenantMembership::updateOrCreate(
                    ['user_id' => $user->getKey()],
                    ['role_id' => $invitation->role_id, 'status' => MembershipStatus::Active, 'invited_by' => $invitation->invited_by],
                );
                // Buildings deleted since the invitation are simply dropped from the scope.
                $membership->applyBuildingScope($invitation->restricted ? Building::whereIn('id', $invitation->building_ids ?? [])->pluck('id')->all() : null);
                $invitation->forceFill(['accepted_at' => now()])->save();
                app(PersonLinker::class)->linkUser($user);
            });

            $user->forceFill(['last_tenant_id' => $invitation->tenant_id])->save();

            return $user;
        });

        Auth::login($user);

        return redirect()->route('tenant.dashboard', ['tenant' => $invitation->tenant->slug]);
    }
}
