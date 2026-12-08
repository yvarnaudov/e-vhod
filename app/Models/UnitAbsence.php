<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A time in which the owner/user and the household do not use the unit (ЗУЕС чл. 7, ал. 2, т. 5). */
class UnitAbsence extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['unit_id', 'from_on', 'to_on', 'note'];

    protected function casts(): array
    {
        return ['from_on' => 'date', 'to_on' => 'date'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
