<?php

namespace App\Entitlements;

use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Tenancy\CurrentTenant;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The single access point for "may this tenant do X?". Resolution order:
 * tenant override  >  plan entitlement  >  registry default.
 */
class Entitlements
{
    /** @var array<string, bool|int|null> */
    private array $values = [];

    private function __construct(private Tenant $tenant)
    {
        // The public project is free for everyone: every feature on, every limit off. The plan mechanism stays for
        // installations that want it (EVERYTHING_FREE=false); the tests run with it so the plan rules stay covered.
        if (config('plans.everything_free')) {
            foreach (Entitlement::all() as $key) {
                $this->values[$key] = Entitlement::isFeature($key) ? true : null;
            }

            return;
        }

        $planValues = $tenant->plan_id
            ? Plan::find($tenant->plan_id)?->entitlements()->pluck('value', 'key')->all() ?? []
            : [];
        $overrides = TenantEntitlementOverride::where('tenant_id', $tenant->getKey())->pluck('value', 'key')->all();

        foreach (Entitlement::all() as $key) {
            $this->values[$key] = array_key_exists($key, $overrides)
                ? $overrides[$key]
                : (array_key_exists($key, $planValues) ? $planValues[$key] : (Entitlement::isFeature($key) ? true : null));
        }
    }

    public static function for(Tenant $tenant): self
    {
        return new self($tenant);
    }

    public static function current(): self
    {
        $current = app(CurrentTenant::class);
        throw_if($current->get() === null, InvalidArgumentException::class, 'No current tenant.');

        return $current->entitlements(fn (Tenant $tenant) => new self($tenant));
    }

    public function allows(string $feature): bool
    {
        $this->assertKnown($feature, feature: true);

        return (bool) $this->values[$feature];
    }

    /** null = unlimited */
    public function limit(string $key): ?int
    {
        $this->assertKnown($key, feature: false);

        return $this->values[$key] === null ? null : (int) $this->values[$key];
    }

    /** May one more item be added when $used already exist? */
    public function canAdd(string $limitKey, int $used): bool
    {
        $limit = $this->limit($limitKey);

        return $limit === null || $used < $limit;
    }

    /** Throws a validation error with an upgrade hint when the feature is not part of the plan. */
    public function ensureAllows(string $feature, string $errorKey = 'entitlement'): void
    {
        if (! $this->allows($feature)) {
            throw ValidationException::withMessages([$errorKey => __('entitlements.feature_locked', ['feature' => Entitlement::label($feature)])]);
        }
    }

    public function ensureCanAdd(string $limitKey, int $used, string $errorKey = 'entitlement'): void
    {
        if (! $this->canAdd($limitKey, $used)) {
            throw ValidationException::withMessages([$errorKey => __('entitlements.limit_reached', [
                'limit' => Entitlement::label($limitKey), 'max' => $this->limit($limitKey),
            ])]);
        }
    }

    /** @return array<string, bool|int|null> */
    public function all(): array
    {
        return $this->values;
    }

    private function assertKnown(string $key, bool $feature): void
    {
        if (! array_key_exists($key, $this->values) || Entitlement::isFeature($key) !== $feature) {
            throw new InvalidArgumentException("Unknown or mismatched entitlement [{$key}].");
        }
    }
}
