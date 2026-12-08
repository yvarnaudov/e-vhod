<?php

namespace App\Http\Controllers\Admin;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Enums\MembershipStatus;
use App\Enums\TenantStatus;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Plan;
use App\Models\PlatformAuditLog;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TenantAdminController extends Controller
{
    public function index(Request $request): Response
    {
        $tenants = Tenant::query()
            ->when($request->query('q'), fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$term}%")->orWhere('slug', 'like', "%{$term}%")))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $ids = $tenants->pluck('id');
        $buildings = Building::withoutGlobalScopes()->whereIn('tenant_id', $ids)->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as c')->pluck('c', 'tenant_id');
        $members = TenantMembership::withoutGlobalScopes()->whereIn('tenant_id', $ids)->where('status', MembershipStatus::Active)
            ->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as c')->pluck('c', 'tenant_id');

        return Inertia::render('Admin/Tenants/Index', [
            'tenants' => $tenants->through(fn (Tenant $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
                'status' => $t->status->value,
                'status_label' => $t->status->label(),
                'buildings' => (int) ($buildings[$t->id] ?? 0),
                'members' => (int) ($members[$t->id] ?? 0),
                'created_at' => $t->created_at->toDateString(),
            ]),
            'filters' => $request->only('q'),
        ]);
    }

    public function show(Tenant $tenant): Response
    {
        $memberships = TenantMembership::withoutGlobalScopes()->where('tenant_id', $tenant->id)->with(['user:id,name,email', 'role:id,name'])->get();

        return Inertia::render('Admin/Tenants/Show', [
            'tenant' => [
                'id' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug, 'status' => $tenant->status->value,
                'created_at' => $tenant->created_at->toDateString(),
            ],
            'plans' => Plan::orderBy('sort')->get(['id', 'name', 'code']),
            'plan_id' => $tenant->plan_id,
            'effective' => collect(Entitlements::for($tenant)->all())->map(fn ($v, $k) => [
                'key' => $k, 'label' => Entitlement::label($k), 'is_limit' => Entitlement::isLimit($k), 'value' => $v,
            ])->values(),
            'overrides' => TenantEntitlementOverride::where('tenant_id', $tenant->id)->orderBy('key')->get()
                ->map(fn ($o) => ['id' => $o->id, 'key' => $o->key, 'label' => Entitlement::label($o->key), 'value' => $o->value, 'reason' => $o->reason]),
            'entitlement_keys' => collect(Entitlement::all())->map(fn ($k) => ['key' => $k, 'label' => Entitlement::label($k), 'is_limit' => Entitlement::isLimit($k)]),
            'statuses' => collect(TenantStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'stats' => [
                'buildings' => Building::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count(),
                'units' => Unit::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count(),
            ],
            'members' => $memberships->map(fn ($m) => [
                'user_id' => $m->user_id,
                'name' => $m->user->name,
                'email' => $m->user->email,
                'role' => $m->role->name,
                'status' => $m->status->value,
            ])->values(),
            'log' => PlatformAuditLog::where('target_tenant_id', $tenant->id)->latest('created_at')->limit(20)->get()
                ->map(fn ($l) => ['action' => $l->action, 'at' => $l->created_at->toDateTimeString(), 'actor' => $l->actor_id]),
        ]);
    }

    public function updateStatus(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::enum(TenantStatus::class)]]);

        $from = $tenant->status->value;
        $tenant->update($data);

        PlatformAuditLog::record('tenant.status_changed', $request->user(), $tenant, details: ['from' => $from, 'to' => $data['status']]);

        return back()->with('success', __('admin.status_updated'));
    }

    public function updatePlan(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate(['plan_id' => ['required', Rule::exists('plans', 'id')]]);

        $from = $tenant->plan_id;
        $tenant->update($data);

        PlatformAuditLog::record('tenant.plan_changed', $request->user(), $tenant, details: ['from' => $from, 'to' => $data['plan_id']]);

        return back()->with('success', __('admin.plan_updated'));
    }

    public function setOverride(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', Rule::in(Entitlement::all())],
            'value' => ['nullable'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $value = Entitlement::normalize($data['key'], $data['value'] ?? null);

        TenantEntitlementOverride::updateOrCreate(
            ['tenant_id' => $tenant->id, 'key' => $data['key']],
            ['value' => $value, 'reason' => $data['reason'] ?? null],
        );

        PlatformAuditLog::record('tenant.override_set', $request->user(), $tenant, details: ['key' => $data['key'], 'value' => $value]);

        return back()->with('success', __('admin.override_saved'));
    }

    public function deleteOverride(Request $request, Tenant $tenant, TenantEntitlementOverride $override): RedirectResponse
    {
        abort_unless($override->tenant_id === $tenant->id, 404);

        $override->delete();

        PlatformAuditLog::record('tenant.override_removed', $request->user(), $tenant, details: ['key' => $override->key]);

        return back()->with('success', __('admin.override_removed'));
    }

    public function impersonate(Request $request, Tenant $tenant, User $user): RedirectResponse
    {
        $admin = $request->user();

        $isActiveMember = TenantMembership::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)->where('user_id', $user->id)
            ->where('status', MembershipStatus::Active)->exists();

        abort_unless($isActiveMember, 404);
        abort_if($user->is_platform_admin, 403);

        PlatformAuditLog::record('impersonation.start', $admin, $tenant, $user);

        $request->session()->regenerate();
        $request->session()->put('impersonator_id', $admin->getKey());
        Auth::login($user);

        return redirect()->route('tenant.dashboard', ['tenant' => $tenant->slug]);
    }

    public function stopImpersonation(Request $request): RedirectResponse
    {
        $adminId = $request->session()->pull('impersonator_id');
        abort_if($adminId === null, 404);

        $target = $request->user();
        $admin = User::findOrFail($adminId);

        PlatformAuditLog::record('impersonation.stop', $admin, null, $target);

        Auth::login($admin);
        $request->session()->regenerate();

        return redirect()->route('admin.tenants.index');
    }
}
