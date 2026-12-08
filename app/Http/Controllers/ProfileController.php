<?php

namespace App\Http\Controllers;

use App\Enums\MembershipStatus;
use App\Enums\TwoFactorPolicy;
use App\Http\Requests\ProfileUpdateRequest;
use App\Models\Passkey;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Passkeys;
use App\Services\TwoFactor;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request, TwoFactor $twoFactor): Response
    {
        $user = $request->user();
        $pending = ! $user->hasTwoFactor() && $user->two_factor_secret !== null;

        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => session('status'),
            'twoFactor' => [
                'enabled' => $user->hasTwoFactor(),
                'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
                // While the setup waits for its first code, the secret is shown so the app can be set up (QR or by hand).
                'pending' => $pending ? ['qr' => $twoFactor->qrSvg($user), 'secret' => $twoFactor->readableSecret($user)] : null,
                'codes_left' => $user->hasTwoFactor() ? $twoFactor->recoveryCodesLeft($user) : null,
                // Organizations that make this user sign in with a second factor.
                'required_by' => $this->requiredBy($user),
                'impersonating' => $request->session()->has('impersonator_id'),
            ],
            // Shown once, right after switching on or renewing them.
            'recoveryCodes' => session('recovery_codes'),
            'passkeys' => [
                // What the Signal API needs to tell the password manager which passkeys still count (never derived in the browser).
                'rp_id' => Passkeys::rpId(),
                'user_handle' => Passkeys::encodedUserHandle($user),
                'list' => $user->passkeys()->latest()->get()->map(fn (Passkey $p) => [
                    'id' => $p->id,
                    'credential_id' => $p->credentialId(),
                    'name' => $p->name,
                    'provider' => Passkeys::providerName($p->aaguid),
                    'synced' => $p->backed_up,
                    'created_at' => $p->created_at->toIso8601String(),
                    'last_used_at' => $p->last_used_at?->toIso8601String(),
                ])->values(),
            ],
        ]);
    }

    /** @return list<string> */
    private function requiredBy(User $user): array
    {
        return $user->memberships()->where('status', MembershipStatus::Active)->with('tenant')->get()
            ->map(fn ($m) => $m->tenant)
            ->filter(fn (?Tenant $tenant) => $tenant && TwoFactorPolicy::requires($tenant, $user))
            ->map(fn (Tenant $tenant) => $tenant->name)
            ->sort()->values()->all();
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
