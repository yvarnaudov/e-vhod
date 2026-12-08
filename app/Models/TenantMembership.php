<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\MembershipStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TenantMembership extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected array $auditIgnore = ['last_seen_at'];

    protected $fillable = ['user_id', 'role_id', 'status', 'invited_by', 'last_seen_at', 'restricted'];

    protected function casts(): array
    {
        return [
            'status' => MembershipStatus::class,
            'last_seen_at' => 'datetime',
            'restricted' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class)->withoutGlobalScopes();
    }

    public function buildingLinks(): HasMany
    {
        return $this->hasMany(MembershipBuilding::class, 'membership_id');
    }

    /** The buildings this member is limited to, or null when they may work in all of them. @return list<string>|null */
    public function scopedBuildingIds(): ?array
    {
        return $this->restricted ? $this->buildingLinks()->pluck('building_id')->all() : null;
    }

    /**
     * Sets the member's building scope: null = every building, a list = only those. Links are diffed, never recreated.
     *
     * @param  list<string>|null  $buildingIds  already validated against the organization
     */
    public function applyBuildingScope(?array $buildingIds): void
    {
        $this->update(['restricted' => $buildingIds !== null]);

        $wanted = collect($buildingIds ?? [])->unique()->values();
        $current = $this->buildingLinks()->get();

        $current->whereNotIn('building_id', $wanted)->each->delete();
        foreach ($wanted->diff($current->pluck('building_id')) as $id) {
            $this->buildingLinks()->create(['building_id' => $id]);
        }
    }
}
