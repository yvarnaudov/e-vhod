<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\AppliesTo;
use App\Enums\CalcMethod;
use App\Enums\CampaignStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An extraordinary collection (извънредна вноска): a target total split over the building's units. */
class Campaign extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $attributes = ['status' => 'draft', 'currency' => 'EUR', 'applies_to' => 'all_units'];

    protected $fillable = [
        'building_id', 'fund_id', 'assembly_id', 'decision_ref', 'applies_to', 'target_ids', 'name', 'description', 'calc_method', 'target_minor', 'currency', 'due_date',
        'status', 'launched_at', 'closed_at', 'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => CampaignStatus::class,
            'calc_method' => CalcMethod::class,
            'applies_to' => AppliesTo::class,
            'target_ids' => 'array',
            'target_minor' => 'integer',
            'due_date' => 'date',
            'launched_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }

    public function assembly(): BelongsTo
    {
        return $this->belongsTo(Assembly::class);
    }

    public function charges(): HasMany
    {
        return $this->hasMany(Charge::class);
    }

    /** For every unit of the building, or only for some (one or more entrances, chosen units). */
    public function isPartial(): bool
    {
        return $this->applies_to !== AppliesTo::AllUnits;
    }

    public function isDraft(): bool
    {
        return $this->status === CampaignStatus::Draft;
    }
}
