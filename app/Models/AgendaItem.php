<?php

namespace App\Models;

use App\Enums\DecisionType;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgendaItem extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['assembly_id', 'position', 'title', 'description', 'decision_type', 'proposal_text', 'related_fee_schedule_id', 'affected_person_id', 'also_by_objects', 'non_attendance', 'result', 'for_pct', 'against_pct', 'abstain_pct'];

    protected function casts(): array
    {
        return ['decision_type' => DecisionType::class, 'also_by_objects' => 'boolean', 'non_attendance' => 'boolean', 'for_pct' => 'float', 'against_pct' => 'float', 'abstain_pct' => 'float'];
    }

    public function assembly(): BelongsTo
    {
        return $this->belongsTo(Assembly::class);
    }

    /** For a decision about a person (the removal of an owner, user or occupant): who it is about. */
    public function affectedPerson(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'affected_person_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(Vote::class);
    }
}
