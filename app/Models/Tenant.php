<?php

namespace App\Models;

use App\Enums\TenantStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    /** Slugs that would collide with application routes. */
    public const RESERVED_SLUGS = [
        'admin', 'api', 'login', 'logout', 'register', 'tenants', 't', 'invitations', 'up', 'profile',
        'dashboard', 'forgot-password', 'reset-password', 'verify-email', 'email', 'confirm-password',
        'password', 'storage', 'build', 'assets', 'www', 'app',
    ];

    /** Mirrors the column defaults so a freshly created tenant is usable without reloading. */
    protected $attributes = ['status' => 'active', 'locale' => 'bg', 'currency' => 'EUR'];

    protected $fillable = [
        'name', 'slug', 'legal_name', 'eik', 'vat_number', 'address', 'city', 'email', 'phone',
        'is_professional_manager', 'manager_register_number', 'manager_register_valid_to', 'manager_insurance_valid_to',
        'status', 'plan_id', 'subscription_status', 'trial_ends_at', 'locale', 'currency', 'settings',
    ];

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'trial_ends_at' => 'datetime',
            'is_professional_manager' => 'boolean',
            'manager_register_valid_to' => 'date',
            'manager_insurance_valid_to' => 'date',
            'settings' => 'array',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
