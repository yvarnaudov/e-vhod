<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The technical passport of a building (ЗУЕС чл. 52–53): who made it and when, the decision of the assembly on its measures, the file itself as a document. */
class TechnicalPassport extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected array $auditIgnore = ['reminded_for'];

    protected $fillable = ['building_id', 'issued_on', 'issued_by', 'number', 'decision_ref', 'reminded_for', 'notes'];

    protected function casts(): array
    {
        return ['issued_on' => 'date', 'reminded_for' => 'date'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function measures(): HasMany
    {
        return $this->hasMany(PassportMeasure::class, 'passport_id')->orderByRaw('deadline is null')->orderBy('deadline')->orderBy('created_at');
    }

    /** Within three months of the issue the assembly decides how the measures are carried out (чл. 53, ал. 2). Null until the issue date is known. */
    public function decisionDueOn(): ?CarbonImmutable
    {
        return $this->issued_on === null ? null : CarbonImmutable::instance($this->issued_on)->startOfDay()->addMonths(3);
    }

    public function needsDecision(): bool
    {
        return $this->issued_on !== null && blank($this->decision_ref) && $this->measures()->where('status', PassportMeasure::OPEN)->exists();
    }
}
