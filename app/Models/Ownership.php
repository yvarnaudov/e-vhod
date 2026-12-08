<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Ownership extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = [
        'unit_id', 'person_id', 'share_numerator', 'share_denominator', 'valid_from', 'valid_to', 'document_ref', 'is_primary_contact',
    ];

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'valid_to' => 'date', 'is_primary_contact' => 'boolean'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function share(): float
    {
        return $this->share_numerator / max(1, $this->share_denominator);
    }

    public function isActive(): bool
    {
        return $this->valid_to === null || $this->valid_to->isFuture() || $this->valid_to->isToday();
    }
}
