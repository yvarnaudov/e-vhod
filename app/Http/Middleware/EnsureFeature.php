<?php

namespace App\Http\Middleware;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware: `feature:feature.reports_pdf`. Sends the user back with an upgrade hint. */
class EnsureFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! Entitlements::current()->allows($feature)) {
            return redirect()->route('tenant.dashboard')
                ->with('error', __('entitlements.feature_locked', ['feature' => Entitlement::label($feature)]));
        }

        return $next($request);
    }
}
