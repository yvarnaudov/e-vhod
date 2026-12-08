<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\OccupancyKind;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Occupancy extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $table = 'occupancies';

    protected $fillable = ['unit_id', 'person_id', 'kind', 'valid_from', 'valid_to', 'fee_exempt_until'];

    protected function casts(): array
    {
        return ['kind' => OccupancyKind::class, 'valid_from' => 'date', 'valid_to' => 'date', 'fee_exempt_until' => 'date'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
