<?php

namespace App\Http\Middleware;

use App\Enums\TwoFactorPolicy;
use App\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after `tenant`: an organization that makes its members sign in with a second factor sends a member without one
 * to their profile to set it up before anything else in that organization opens. Other organizations are not affected.
 */
class EnsureTwoFactor
{
    public function __construct(private CurrentTenant $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tenant = $this->current->get();

        // A platform admin acting as a member has passed their own sign-in; they cannot set up the member's phone.
        $impersonating = $request->hasSession() && $request->session()->has('impersonator_id');

        if ($user && $tenant && ! $impersonating && ! $user->hasTwoFactor() && TwoFactorPolicy::requires($tenant, $user)) {
            abort_if($request->expectsJson(), 403, __('two_factor.required', ['organization' => $tenant->name]));

            return redirect()->route('profile.edit')->with('warning', __('two_factor.required', ['organization' => $tenant->name]));
        }

        return $next($request);
    }
}
