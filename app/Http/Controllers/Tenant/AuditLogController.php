<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Read-only viewer of the append-only journal (permission `audit.view`). */
class AuditLogController extends Controller
{
    /** Types shown in the filter, in display order. */
    public const TYPES = [
        'payment', 'charge', 'expense', 'fee_schedule', 'ownership', 'occupancy', 'person', 'unit', 'building', 'bank_account',
        'assembly', 'role', 'tenant_membership', 'supplier', 'document', 'announcement', 'animal', 'unit_absence',
    ];

    public function __invoke(Request $request): Response
    {
        Gate::authorize('audit.view');

        $filters = $request->validate([
            'type' => ['nullable', 'string', 'max:40'], 'action' => ['nullable', 'string', 'max:40'], 'user' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'q' => ['nullable', 'string', 'max:100'], 'record' => ['nullable', 'uuid'],
        ]);

        $list = AuditLog::query()
            ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('auditable_type', $v))
            ->when($filters['action'] ?? null, fn ($q, $v) => $q->where('action', $v))
            ->when($filters['user'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($filters['record'] ?? null, fn ($q, $v) => $q->where('auditable_id', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', CarbonImmutable::parse($v)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', CarbonImmutable::parse($v)->endOfDay()))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where('label', 'like', "%{$v}%"))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(30)->withQueryString();

        // Memberships and permission lists carry ids; resolve them to names with two queries for the whole page.
        $userNames = User::whereIn('id', $list->getCollection()->flatMap(fn (AuditLog $l) => [$l->new_values['user_id'] ?? null, $l->old_values['user_id'] ?? null])->filter()->unique())->pluck('name', 'id');
        $roleNames = Role::whereIn('id', $list->getCollection()->flatMap(fn (AuditLog $l) => [$l->new_values['role_id'] ?? null, $l->old_values['role_id'] ?? null])->filter()->unique())->pluck('name', 'id');

        $users = AuditLog::whereNotNull('user_id')->select('user_id', 'user_name')->distinct()->orderBy('user_name')->get();

        return Inertia::render('Tenant/Audit/Index', [
            'entries' => $list->through(fn (AuditLog $l) => [
                'id' => $l->id,
                'at' => $l->created_at->format('d.m.Y H:i:s'),
                'user' => $l->user_name ?? __('audit.system'),
                'action' => $l->action,
                'action_label' => __('audit.actions.'.$l->action) !== 'audit.actions.'.$l->action ? __('audit.actions.'.$l->action) : $l->action,
                'type' => $l->auditable_type,
                'type_label' => __('audit.types.'.$l->auditable_type) !== 'audit.types.'.$l->auditable_type ? __('audit.types.'.$l->auditable_type) : $l->auditable_type,
                'label' => $l->label ?? ($userNames[$l->new_values['user_id'] ?? $l->old_values['user_id'] ?? ''] ?? null),
                'record' => $l->auditable_id,
                'changes' => $this->changes($l, $userNames->all(), $roleNames->all()),
                'ip' => $l->ip,
            ]),
            'filters' => $filters,
            'types' => collect(self::TYPES)->map(fn ($t) => ['value' => $t, 'label' => __('audit.types.'.$t)])->all(),
            'actions' => collect(['created', 'updated', 'deleted', 'permissions_changed', 'person_exported', 'person_anonymised'])->map(fn ($a) => ['value' => $a, 'label' => __('audit.actions.'.$a)])->all(),
            'users' => $users->map(fn ($u) => ['id' => $u->user_id, 'name' => $u->user_name])->all(),
        ]);
    }

    /**
     * One line per attribute: [name, old, new]. Ids of users/roles are shown as names.
     *
     * @param  array<string, string>  $userNames
     * @param  array<string, string>  $roleNames
     * @return list<array{field: string, old: ?string, new: ?string}>
     */
    private function changes(AuditLog $l, array $userNames, array $roleNames): array
    {
        $old = $l->old_values ?? [];
        $new = $l->new_values ?? [];
        $show = function (string $key, mixed $v) use ($userNames, $roleNames): ?string {
            if ($v === null) {
                return null;
            }
            if ($key === 'user_id') {
                return $userNames[$v] ?? (string) $v;
            }
            if ($key === 'role_id') {
                return $roleNames[$v] ?? (string) $v;
            }
            if (is_array($v)) {
                return implode(', ', array_map(fn ($x) => (string) $x, $v));
            }
            if (str_ends_with($key, '_minor') && is_numeric($v)) {
                return number_format($v / 100, 2, ',', ' ');
            }

            return is_bool($v) ? ($v ? '1' : '0') : (string) $v;
        };

        $out = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            // A created/deleted entry lists every attribute; an update lists only what changed.
            if (($old[$key] ?? null) === ($new[$key] ?? null)) {
                continue;
            }
            $out[] = ['field' => __('audit.fields.'.$key) !== 'audit.fields.'.$key ? __('audit.fields.'.$key) : $key, 'old' => $show($key, $old[$key] ?? null), 'new' => $show($key, $new[$key] ?? null)];
        }

        return $out;
    }
}
