<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\DeclarationForm;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A signed declaration by which a unit votes without attending the meeting (ЗУЕС чл. 17а). One per unit and assembly. */
class AbsenteeDeclaration extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['assembly_id', 'unit_id', 'signer_name', 'form', 'document_ref', 'received_on', 'recorded_by'];

    protected function casts(): array
    {
        return ['form' => DeclarationForm::class, 'received_on' => 'date'];
    }

    public function assembly(): BelongsTo
    {
        return $this->belongsTo(Assembly::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(Vote::class, 'declaration_id');
    }
}
