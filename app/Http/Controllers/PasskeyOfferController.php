<?php

namespace App\Http\Controllers;

use App\Exceptions\PasskeyException;
use App\Services\Passkeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The passkey the password manager saves on its own right after a sign-in with the password (conditional create): no password asked
 * again (it was just given) and no dialog. JSON both ways, so the page the user is on is not reloaded.
 */
class PasskeyOfferController extends Controller
{
    public function __construct(private Passkeys $passkeys) {}

    public function options(Request $request): JsonResponse
    {
        $this->guard($request);

        // No offer (already asked in this sign-in, e.g. after a reload, or none given): nothing to do, which is not an error. A 4xx
        // here would show up in the browser's console on an ordinary page.
        try {
            return response()->json($this->passkeys->offerOptions($request->user(), $request->session()));
        } catch (PasskeyException) {
            return response()->json(null, 204);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $this->guard($request);
        $data = $request->validate(['credential' => ['required', 'string', 'max:20000']]);

        try {
            $passkey = $this->passkeys->register($request->user(), $data['credential'], null, $request->session(), conditional: true);
        } catch (PasskeyException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Shown on the next page the user opens (or at once, if the page asks for the flash again).
        $request->session()->flash('success', __('passkeys.added_automatically', ['name' => $passkey->name]));

        return response()->json(['name' => $passkey->name], 201);
    }

    private function guard(Request $request): void
    {
        abort_if($request->session()->has('impersonator_id'), 403);
    }
}
