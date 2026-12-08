<?php

namespace App\Models;

use App\Enums\DocumentVisibility;
use App\Enums\MembershipStatus;
use App\Enums\Permission;
use App\Tenancy\CurrentTenant;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

#[Fillable(['name', 'email', 'phone', 'password', 'locale'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable, SoftDeletes;

    /** Version of the privacy notice (resources/js/Pages/Privacy.vue) that sign-up asks to acknowledge; bump it when the text changes. */
    public const TERMS_VERSION = '2026-11-23';

    /** @var array<string, Collection<int, string>> permission keys cached per tenant id */
    private array $permissionCache = [];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_platform_admin' => 'boolean',
            'notification_preferences' => 'array',
            'terms_accepted_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_step' => 'integer',
        ];
    }

    /** Signing in asks for a code from the authenticator app (or a recovery code) after the password. */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    /** All memberships across tenants (not tenant-scoped). */
    /** Devices of this user that may receive web push. */
    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    /** Passkeys: signing in with the phone's or computer's lock (fingerprint, face, PIN) instead of the password and code. */
    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkey::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class)->withoutGlobalScopes();
    }

    public function membershipFor(Tenant $tenant): ?TenantMembership
    {
        return $this->memberships()
            ->where('tenant_id', $tenant->getKey())
            ->where('status', MembershipStatus::Active)
            ->with(['role' => fn ($q) => $q->withoutGlobalScopes()->with('permissions')])
            ->first();
    }

    public function belongsToTenant(Tenant $tenant): bool
    {
        return $this->membershipFor($tenant) !== null;
    }

    /** @return Collection<int, string> */
    public function permissionKeysIn(Tenant $tenant): Collection
    {
        return $this->permissionCache[$tenant->getKey()] ??= $this->membershipFor($tenant)
            ?->role->permissions->pluck('permission')
            ?? collect();
    }

    /**
     * Which document visibilities this user may see in the tenant: null = all (staff), otherwise the list for a portal role.
     *
     * @return list<string>|null
     */
    public function documentVisibilities(Tenant $tenant): ?array
    {
        $roleKey = $this->membershipFor($tenant)?->role->key;

        return in_array($roleKey, ['owner', 'resident'], true) ? DocumentVisibility::forPortalRole($roleKey) : null;
    }

    /** Permission check within the current tenant. */
    public function hasPermission(Permission|string $permission): bool
    {
        $tenant = app(CurrentTenant::class)->get();

        if ($tenant === null) {
            return false;
        }

        $key = $permission instanceof Permission ? $permission->value : $permission;

        return $this->permissionKeysIn($tenant)->contains($key);
    }
}
