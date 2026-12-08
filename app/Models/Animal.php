<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\AnimalSpecies;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An animal kept in a unit (ЗУЕС чл. 7, ал. 6). Counts as one person in the management fees while it is taken out (чл. 51, ал. 7). */
class Animal extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['unit_id', 'species', 'name', 'vet_passport_number', 'taken_out', 'registered_on', 'removed_on'];

    protected function casts(): array
    {
        return ['species' => AnimalSpecies::class, 'taken_out' => 'boolean', 'registered_on' => 'date', 'removed_on' => 'date'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function isActive(): bool
    {
        return $this->removed_on === null || $this->removed_on->isFuture() || $this->removed_on->isToday();
    }
}
