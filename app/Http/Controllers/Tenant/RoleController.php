<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('roles.manage');

        return Inertia::render('Tenant/Roles/Index', [
            'roles' => Role::with('permissions')->withCount('memberships')->orderBy('name')->get()->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'description' => $r->description,
                'is_system' => $r->is_system,
                'locked' => $r->key === 'admin',
                'members' => $r->memberships_count,
                'permissions' => $r->permissions->count(),
            ]),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('roles.manage');

        return Inertia::render('Tenant/Roles/Form', ['role' => null, 'permissions' => $this->permissionOptions()]);
    }

    public function store(Request $request, CurrentTenant $current): RedirectResponse
    {
        Gate::authorize('roles.manage');

        $data = $this->validated($request, $current);

        DB::transaction(function () use ($data) {
            $role = Role::create(['name' => $data['name'], 'description' => $data['description'] ?? null]);
            $this->syncPermissions($role, $data['permissions']);
        });

        return redirect()->route('tenant.roles.index')->with('success', __('roles_ui.created'));
    }

    public function edit(Role $role): Response
    {
        Gate::authorize('roles.manage');

        $role->load('permissions');

        return Inertia::render('Tenant/Roles/Form', [
            'role' => [
                'id' => $role->id,
                'name' => $role->name,
                'description' => $role->description,
                'is_system' => $role->is_system,
                'locked' => $role->key === 'admin',
                'permissions' => $role->permissions->pluck('permission')->values(),
            ],
            'permissions' => $this->permissionOptions(),
        ]);
    }

    public function update(Request $request, Role $role, CurrentTenant $current): RedirectResponse
    {
        Gate::authorize('roles.manage');
        abort_if($role->key === 'admin', 403, __('roles_ui.admin_locked'));

        $data = $this->validated($request, $current, $role);

        DB::transaction(function () use ($role, $data) {
            // System roles keep their name; only custom roles can be renamed.
            $role->update($role->is_system
                ? ['description' => $data['description'] ?? $role->description]
                : ['name' => $data['name'], 'description' => $data['description'] ?? null]);
            $this->syncPermissions($role, $data['permissions']);
        });

        return redirect()->route('tenant.roles.index')->with('success', __('roles_ui.updated'));
    }

    public function destroy(Role $role): RedirectResponse
    {
        Gate::authorize('roles.manage');
        abort_if($role->is_system, 403, __('roles_ui.system_protected'));

        if ($role->memberships()->exists()) {
            return back()->with('error', __('roles_ui.in_use'));
        }

        $role->delete();

        return redirect()->route('tenant.roles.index')->with('success', __('roles_ui.deleted'));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, CurrentTenant $current, ?Role $role = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255',
                Rule::unique('roles', 'name')->where('tenant_id', $current->id())->ignore($role?->getKey())],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::in(array_column(Permission::cases(), 'value'))],
        ]) + ['permissions' => []];
    }

    /** Diff instead of delete-and-recreate so ids are stable. */
    private function syncPermissions(Role $role, array $keys): void
    {
        $keys = array_values(array_unique($keys));

        $before = $role->permissions()->pluck('permission')->sort()->values()->all();

        $role->permissions()->whereNotIn('permission', $keys)->delete();

        foreach (array_diff($keys, $before) as $key) {
            $role->permissions()->create(['permission' => $key]);
        }

        $after = collect($keys)->sort()->values()->all();
        if ($before !== $after) {
            AuditLog::note('permissions_changed', 'role', $role->getKey(), $role->name, ['permissions' => $before], ['permissions' => $after]);
        }
    }

    /** @return list<array{value: string, label: string, group: string}> */
    private function permissionOptions(): array
    {
        return array_map(fn (Permission $p) => [
            'value' => $p->value,
            'label' => $p->label(),
            'group' => explode('.', $p->value)[0],
        ], Permission::cases());
    }
}
