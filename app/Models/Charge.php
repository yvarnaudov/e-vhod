<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\ChargeStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Charge extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected array $auditEvents = ['updated', 'deleted'];

    protected array $auditIgnore = ['status', 'paid_minor', 'reminded_at', 'generated_at', 'notified_at'];

    protected $fillable = [
        'building_id', 'unit_id', 'fee_schedule_id', 'campaign_id', 'period', 'description', 'amount_minor', 'currency', 'due_date',
        'status', 'paid_minor', 'void_reason', 'generated_at', 'reminded_at', 'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ChargeStatus::class,
            'amount_minor' => 'integer',
            'paid_minor' => 'integer',
            'due_date' => 'date',
            'generated_at' => 'datetime',
            'reminded_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(FeeSchedule::class, 'fee_schedule_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function outstandingMinor(): int
    {
        return $this->status === ChargeStatus::Void ? 0 : $this->amount_minor - $this->paid_minor;
    }
}
