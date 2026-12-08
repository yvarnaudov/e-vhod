<?php

namespace App\Http\Controllers;

use App\Enums\MembershipStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TenantSwitcherController extends Controller
{
    public function index(Request $request): Response
    {
        $tenants = $request->user()->memberships()
            ->where('status', MembershipStatus::Active)
            ->with(['tenant', 'role'])
            ->get()
            ->map(fn ($m) => [
                'id' => $m->tenant->id,
                'name' => $m->tenant->name,
                'slug' => $m->tenant->slug,
                'role' => $m->role->name,
            ])
            ->values();

        return Inertia::render('Tenants/Index', ['tenants' => $tenants]);
    }
}
