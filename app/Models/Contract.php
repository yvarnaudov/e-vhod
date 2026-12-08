<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** An agreement with a supplier (lift maintenance, cleaning, insurance…). Reminders go out before it ends. */
class Contract extends Model
{
    use Auditable, BelongsToTenant, HasUuids, SoftDeletes;

    public const ACTIVE = 'active';

    public const EXPIRING = 'expiring';

    public const EXPIRED = 'expired';

    public const OPEN_ENDED = 'open_ended';

    protected array $auditIgnore = ['reminded_for'];

    protected $attributes = ['currency' => 'EUR', 'renewal_notice_days' => 30];

    protected $fillable = [
        'building_id', 'supplier_id', 'subject', 'starts_on', 'ends_on', 'amount_minor', 'currency', 'renewal_notice_days', 'notes', 'reminded_for',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'amount_minor' => 'integer',
            'renewal_notice_days' => 'integer',
            'reminded_for' => 'date',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    /** open_ended | active | expiring (inside the notice window) | expired */
    public function state(): string
    {
        if ($this->ends_on === null) {
            return self::OPEN_ENDED;
        }

        if ($this->ends_on->lt(today())) {
            return self::EXPIRED;
        }

        return $this->ends_on->lte(today()->addDays($this->renewal_notice_days)) ? self::EXPIRING : self::ACTIVE;
    }

    public function daysLeft(): ?int
    {
        return $this->ends_on === null ? null : (int) today()->diffInDays($this->ends_on, false);
    }
}
