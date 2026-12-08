<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Passkeys;
use App\Services\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The second step of signing in. The password was right (AuthenticatedSessionController), the user is NOT signed in yet:
 * only their id waits in the session, for a few minutes, until the code from the app or a recovery code is given.
 */
class TwoFactorChallengeController extends Controller
{
    private const SESSION_KEY = 'login.two_factor';

    /** How long the password step stays good for. */
    private const MINUTES = 10;

    /** Wrong codes allowed per minute for one sign-in. */
    private const ATTEMPTS = 5;

    public static function remember(Request $request, User $user, bool $remember): void
    {
        $request->session()->put(self::SESSION_KEY, [
            'id' => $user->getKey(),
            'remember' => $remember,
            'expires' => now()->addMinutes(self::MINUTES)->getTimestamp(),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        if ($this->pendingUser($request) === null) {
            return $this->restart($request);
        }

        return Inertia::render('Auth/TwoFactorChallenge');
    }

    public function store(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->pendingUser($request);

        if ($user === null) {
            return $this->restart($request);
        }

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:40'],
        ]);
        $field = filled($data['recovery_code'] ?? null) ? 'recovery_code' : 'code';

        $key = 'two-factor|'.$user->getKey();
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            throw ValidationException::withMessages([$field => trans('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)])]);
        }

        $ok = $field === 'recovery_code'
            ? $twoFactor->acceptRecoveryCode($user, (string) $data['recovery_code'])
            : $twoFactor->acceptCode($user, (string) ($data['code'] ?? ''));

        if (! $ok) {
            RateLimiter::hit($key);

            throw ValidationException::withMessages([$field => __($field === 'code' ? 'two_factor.invalid_code' : 'two_factor.invalid_recovery_code')]);
        }

        RateLimiter::clear($key);
        $remember = (bool) $request->session()->pull(self::SESSION_KEY)['remember'];

        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();
        Passkeys::offerAfterPasswordSignIn($user, $request->session()); // both factors given: now the password manager may save a passkey

        if ($field === 'recovery_code') {
            $left = $twoFactor->recoveryCodesLeft($user);
            $request->session()->flash('warning', trans_choice('two_factor.recovery_used', $left, ['count' => $left]));
        }

        return redirect()->intended(route('home', absolute: false));
    }

    /** The user whose password was just accepted, while the step is still good and they still have the factor on. */
    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::SESSION_KEY);

        if (! is_array($pending) || ($pending['expires'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        $user = User::find($pending['id'] ?? null);

        return $user?->hasTwoFactor() ? $user : null;
    }

    private function restart(Request $request): RedirectResponse
    {
        $had = $request->session()->has(self::SESSION_KEY);
        $request->session()->forget(self::SESSION_KEY);

        $redirect = redirect()->route('login');

        return $had ? $redirect->with('status', __('two_factor.expired')) : $redirect;
    }
}
