<?php

namespace App\Http\Controllers;

use App\Enums\MembershipStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        $memberships = $user->memberships()->where('status', MembershipStatus::Active)->with('tenant')->get();

        $last = $memberships->firstWhere('tenant_id', $user->last_tenant_id) ?? $memberships->first();

        if ($memberships->count() === 1 || ($last && $user->last_tenant_id)) {
            return redirect()->route('tenant.dashboard', ['tenant' => $last->tenant->slug]);
        }

        return redirect()->route('tenants.index');
    }
}
