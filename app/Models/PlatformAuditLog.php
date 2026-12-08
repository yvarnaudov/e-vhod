<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Append-only log of super-admin actions. Deliberately NOT tenant-scoped. */
class PlatformAuditLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['actor_id', 'target_tenant_id', 'target_user_id', 'action', 'details', 'ip'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public static function record(string $action, ?User $actor, ?Tenant $tenant = null, ?User $target = null, array $details = []): self
    {
        return static::create([
            'actor_id' => $actor?->getKey(),
            'target_tenant_id' => $tenant?->getKey(),
            'target_user_id' => $target?->getKey(),
            'action' => $action,
            'details' => $details ?: null,
            'ip' => request()->ip(),
        ]);
    }
}
