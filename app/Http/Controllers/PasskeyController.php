<?php

namespace App\Http\Controllers;

use App\Exceptions\PasskeyException;
use App\Models\Passkey;
use App\Services\Passkeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Passkeys in the profile: add one (password, then the device's own dialog), rename, remove. */
class PasskeyController extends Controller
{
    public function __construct(private Passkeys $passkeys) {}

    /** Step 1 (JSON, from the browser): a new sign-in method needs the password, like switching on two-factor. */
    public function options(Request $request): JsonResponse
    {
        $this->guard($request);
        $request->validate(['password' => ['required', 'current_password']]);

        return response()->json($this->passkeys->registrationOptions($request->user(), $request->session()));
    }

    /** Step 2: what the device answered. */
    public function store(Request $request): RedirectResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'credential' => ['required', 'string', 'max:20000'],
            'name' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $passkey = $this->passkeys->register($request->user(), $data['credential'], $data['name'] ?? null, $request->session());
        } catch (PasskeyException $e) {
            throw ValidationException::withMessages(['passkey' => $e->getMessage()]);
        }

        return back()->with('success', __('passkeys.added', ['name' => $passkey->name]));
    }

    public function update(Request $request, Passkey $passkey): RedirectResponse
    {
        $this->guard($request);
        $this->own($request, $passkey);
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $passkey->update(['name' => trim($data['name'])]);

        return back();
    }

    public function destroy(Request $request, Passkey $passkey): RedirectResponse
    {
        $this->guard($request);
        $this->own($request, $passkey);

        $this->passkeys->remove($passkey);

        return back()->with('success', __('passkeys.removed', ['name' => $passkey->name]));
    }

    /** Another user's passkey does not exist as far as this user can tell. */
    private function own(Request $request, Passkey $passkey): void
    {
        abort_unless($passkey->user_id === $request->user()->getKey(), 404);
    }

    /** A platform admin acting as someone else never changes how that person signs in. */
    private function guard(Request $request): void
    {
        abort_if($request->session()->has('impersonator_id'), 403);
    }
}
