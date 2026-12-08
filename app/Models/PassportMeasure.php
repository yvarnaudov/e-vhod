<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A measure or instruction of the technical passport (ЗУЕС чл. 53, ал. 1): binding for the owners, paid from the fund «Ремонт и обновяване» (чл. 50, ал. 4, т. 2). */
class PassportMeasure extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    public const OPEN = 'open';

    public const DONE = 'done';

    protected array $auditIgnore = ['reminded_for'];

    protected $fillable = ['building_id', 'passport_id', 'description', 'deadline', 'estimated_cost_minor', 'status', 'done_on', 'expense_id', 'reminded_for', 'notes'];

    protected function casts(): array
    {
        return ['deadline' => 'date', 'done_on' => 'date', 'reminded_for' => 'date', 'estimated_cost_minor' => 'integer'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function passport(): BelongsTo
    {
        return $this->belongsTo(TechnicalPassport::class, 'passport_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }
}
