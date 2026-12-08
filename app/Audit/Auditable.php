<?php

namespace App\Audit;

use App\Models\AuditLog;
use Illuminate\Support\Str;

/**
 * Journals create / update / delete of a tenant-owned model into `audit_logs`.
 *
 * Per model (all optional properties):
 *  - `$auditEvents`  which of created|updated|deleted to record (default all three)
 *  - `$auditIgnore`  attributes that are noise (timestamps are always ignored)
 *  - `$auditMask`    attributes whose change is recorded but whose VALUES are not (personal data)
 *  - `auditLabel()`  a human title built from the model's own attributes (no relations: they would lazy-load)
 *
 * Bulk query updates/deletes do not fire model events and are therefore not journaled; code that matters uses models.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        // Listeners must not return false: Eloquent would stop the remaining listeners (e.g. a model's own `created` hook).
        static::created(function ($m) {
            if (in_array('created', $m->auditEvents(), true)) {
                $m->writeAudit('created', null, $m->getAttributes());
            }
        });
        static::updated(function ($m) {
            if (in_array('updated', $m->auditEvents(), true)) {
                $m->writeAudit('updated', $m->getRawOriginal(), $m->getChanges(), true);
            }
        });
        static::deleted(function ($m) {
            if (in_array('deleted', $m->auditEvents(), true)) {
                $m->writeAudit('deleted', $m->getAttributes(), null);
            }
        });
    }

    /** @return list<string> */
    public function auditEvents(): array
    {
        return property_exists($this, 'auditEvents') ? $this->auditEvents : ['created', 'updated', 'deleted'];
    }

    public static function auditType(): string
    {
        return Str::snake(class_basename(static::class));
    }

    public function auditLabel(): ?string
    {
        foreach (['name', 'title', 'receipt_number', 'description', 'bank_name', 'number'] as $key) {
            if (filled($this->getAttribute($key))) {
                return (string) $this->getAttribute($key);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function writeAudit(string $action, ?array $before, ?array $after, bool $onlyChanged = false): void
    {
        $skip = array_merge(['created_at', 'updated_at', 'deleted_at', 'tenant_id', 'id'], (property_exists($this, 'auditIgnore') ? $this->auditIgnore : []));
        $mask = property_exists($this, 'auditMask') ? $this->auditMask : [];

        $clean = function (?array $values, ?array $keys = null) use ($skip, $mask): ?array {
            if ($values === null) {
                return null;
            }

            $out = [];
            foreach ($values as $key => $value) {
                if (in_array($key, $skip, true) || ($keys !== null && ! in_array($key, $keys, true))) {
                    continue;
                }
                $out[$key] = in_array($key, $mask, true) ? '•••' : $value;
            }

            return $out;
        };

        $keys = $onlyChanged ? array_keys($after ?? []) : null;
        $new = $clean($after, $keys);

        if ($onlyChanged && $new === []) {
            return; // only timestamps / ignored columns changed
        }

        AuditLog::note($action, static::auditType(), $this->getKey(), $this->auditLabel(), $clean($before, $keys), $new, $this->tenant_id);
    }
}
