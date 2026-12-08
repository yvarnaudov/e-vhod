<?php

namespace App\Http\Controllers;

use App\Services\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Two-factor sign-in in the profile: switch on (scan, then confirm with a code), new recovery codes, switch off. */
class TwoFactorController extends Controller
{
    public function __construct(private TwoFactor $twoFactor) {}

    /** Step 1: a new secret to scan. Starting over while it is on switches it off until the new one is confirmed. */
    public function store(Request $request): RedirectResponse
    {
        $this->guard($request);
        $request->validate(['password' => ['required', 'current_password']]);

        $user = $request->user();
        if ($user->hasTwoFactor()) {
            $this->twoFactor->disable($user);
        }
        $this->twoFactor->start($user);

        return back();
    }

    /** Step 2: the code from the app proves it was scanned; the recovery codes are shown this once. */
    public function confirm(Request $request): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);

        $codes = $this->twoFactor->confirm($request->user(), $data['code']);

        if ($codes === null) {
            throw ValidationException::withMessages(['code' => __('two_factor.invalid_code')]);
        }

        return back()->with('success', __('two_factor.enabled'))->with('recovery_codes', $codes);
    }

    public function recoveryCodes(Request $request): RedirectResponse
    {
        $this->guard($request);
        $request->validate(['password' => ['required', 'current_password']]);
        abort_unless($request->user()->hasTwoFactor(), 409);

        $codes = $this->twoFactor->regenerateRecoveryCodes($request->user());

        return back()->with('success', __('two_factor.codes_regenerated'))->with('recovery_codes', $codes);
    }

    /** Switches it off, or drops a setup that was never confirmed. */
    public function destroy(Request $request): RedirectResponse
    {
        $this->guard($request);
        $wasOn = $request->user()->hasTwoFactor();

        // Dropping a setup that was never confirmed changes nothing about signing in: no password needed for that.
        if ($wasOn) {
            $request->validate(['password' => ['required', 'current_password']]);
        }

        $this->twoFactor->disable($request->user());

        return $wasOn ? back()->with('success', __('two_factor.disabled')) : back();
    }

    /** A platform admin acting as someone else never changes how that person signs in. */
    private function guard(Request $request): void
    {
        abort_if($request->session()->has('impersonator_id'), 403);
    }
}
