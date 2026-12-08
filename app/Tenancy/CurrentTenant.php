<?php

namespace App\Tenancy;

use App\Models\Tenant;

/**
 * Holds the tenant of the current request / job. Bound as a scoped singleton.
 */
class CurrentTenant
{
    private ?Tenant $tenant = null;

    private int $bypass = 0;

    /** Per-request memo of the resolved entitlements; reset whenever the tenant changes. */
    private ?object $entitlements = null;

    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;
        $this->entitlements = null;
    }

    public function entitlements(callable $resolve): object
    {
        return $this->entitlements ??= $resolve($this->tenant);
    }

    public function get(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?string
    {
        return $this->tenant?->getKey();
    }

    public function isBypassed(): bool
    {
        return $this->bypass > 0;
    }

    /** Run a callback as the given tenant, restoring the previous one afterwards. */
    public function run(Tenant $tenant, callable $callback): mixed
    {
        $previous = $this->tenant;
        $previousEntitlements = $this->entitlements;
        $this->tenant = $tenant;
        $this->entitlements = null;

        try {
            // Acting as the organization itself (commands, jobs, fixtures): the member's building restriction does not apply.
            return app(BuildingAccess::class)->lifted($callback);
        } finally {
            $this->tenant = $previous;
            $this->entitlements = $previousEntitlements;
        }
    }

    /** Run a callback without tenant scoping (super-admin, seeders, tests). */
    public function withoutTenancy(callable $callback): mixed
    {
        $this->bypass++;

        try {
            return $callback();
        } finally {
            $this->bypass--;
        }
    }
}
