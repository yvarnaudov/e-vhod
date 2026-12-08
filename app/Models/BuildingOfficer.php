<?php

namespace App\Models;

use App\Enums\OfficerPosition;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BuildingOfficer extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['building_id', 'person_id', 'position', 'valid_from', 'valid_to', 'reminded_for'];

    protected function casts(): array
    {
        return ['position' => OfficerPosition::class, 'valid_from' => 'date', 'valid_to' => 'date', 'reminded_for' => 'date'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
