<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\PasskeyException;
use App\Http\Controllers\Controller;
use App\Services\Passkeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signing in with a passkey, from the sign-in page (a button, or the browser's own suggestion in the e-mail field).
 * The passkey is the device plus the user's fingerprint, face or PIN: two factors, so neither the password nor the code is asked.
 */
class PasskeyLoginController extends Controller
{
    public function __construct(private Passkeys $passkeys) {}

    /** JSON for the browser: a fresh challenge, any passkey of this site may answer it. */
    public function options(Request $request): JsonResponse
    {
        return response()->json($this->passkeys->loginOptions($request->session()));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'credential' => ['required', 'string', 'max:20000'],
            'remember' => ['boolean'],
        ]);

        try {
            $user = $this->passkeys->login($data['credential'], $request->session());
        } catch (PasskeyException $e) {
            // `passkey_unknown` lets the page tell the browser to forget a passkey this site no longer knows (Signal API).
            return back()->withErrors(['passkey' => $e->getMessage()] + ($e->reason === 'unknown' ? ['passkey_unknown' => '1'] : []));
        }

        $request->session()->forget('login.two_factor'); // a half-done password sign-in is not needed any more
        Auth::guard('web')->login($user, (bool) ($data['remember'] ?? false));
        $request->session()->regenerate();

        return redirect()->intended(route('home', absolute: false));
    }
}
