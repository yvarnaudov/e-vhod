<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Append-only journal of who changed what. Rows are never updated; only the retention command and anonymisation remove/scrub them. */
class AuditLog extends Model
{
    use BelongsToTenant, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'user_name', 'action', 'auditable_type', 'auditable_id', 'label', 'old_values', 'new_values', 'ip'];

    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('The audit log is append-only.'));
        static::deleting(fn () => throw new \LogicException('The audit log is append-only.'));
    }

    /**
     * Writes one entry for the current user. $tenantId is only needed outside a tenant context.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    public static function note(string $action, string $type, ?string $id, ?string $label, ?array $old = null, ?array $new = null, ?string $tenantId = null): self
    {
        $user = auth()->user();

        return static::create([
            'tenant_id' => $tenantId,
            'user_id' => $user?->getKey(),
            'user_name' => $user?->name,
            'action' => $action,
            'auditable_type' => $type,
            'auditable_id' => $id,
            'label' => $label !== null ? mb_substr($label, 0, 255) : null,
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }
}
