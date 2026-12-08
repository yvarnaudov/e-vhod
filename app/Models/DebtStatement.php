<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A document for the presence or absence of debts to the етажна собственост, as it was issued (ЗУЕС чл. 23, ал. 1, т. 12). */
class DebtStatement extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = [
        'unit_id', 'year', 'seq', 'number', 'issued_on', 'requested_by', 'outstanding_minor', 'overdue_minor', 'credit_minor', 'has_debts', 'lines', 'issued_by',
    ];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date', 'outstanding_minor' => 'integer', 'overdue_minor' => 'integer', 'credit_minor' => 'integer',
            'has_debts' => 'boolean', 'lines' => 'array',
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
