<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\AppliesTo;
use App\Enums\CalcMethod;
use App\Enums\FeeKind;
use App\Enums\Frequency;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FeeSchedule extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = [
        'building_id', 'fund_id', 'name', 'kind', 'calc_method', 'amount_minor', 'frequency', 'starts_on', 'ends_on',
        'due_day', 'applies_to', 'target_ids', 'active', 'notes', 'decision_ref',
    ];

    protected function casts(): array
    {
        return [
            'kind' => FeeKind::class,
            'calc_method' => CalcMethod::class,
            'frequency' => Frequency::class,
            'applies_to' => AppliesTo::class,
            'amount_minor' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'target_ids' => 'array',
            'active' => 'boolean',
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

    public function charges(): HasMany
    {
        return $this->hasMany(Charge::class);
    }
}
