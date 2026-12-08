<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** The answers of one unit (`unit_id` set) or, in an anonymous survey, of somebody (`unit_id` null, no timestamps). */
class SurveyAnswer extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    /** Random, not time-ordered: in an anonymous survey the order of the ids must not say whose answer is whose. */
    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected $fillable = ['survey_id', 'unit_id', 'answers'];

    protected function casts(): array
    {
        return ['answers' => 'array'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
