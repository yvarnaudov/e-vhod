<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\ExpenseStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = [
        'building_id', 'fund_id', 'category_id', 'supplier_id', 'amount_minor', 'currency', 'incurred_on', 'paid_on',
        'document_number', 'description', 'decision_ref', 'urgent_repair', 'status', 'created_by', 'approved_by', 'approved_at', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => ExpenseStatus::class,
            'amount_minor' => 'integer',
            'urgent_repair' => 'boolean',
            'incurred_on' => 'date',
            'paid_on' => 'date',
            'approved_at' => 'datetime',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Can still be edited (nothing has left the fund yet). */
    public function isEditable(): bool
    {
        return in_array($this->status, [ExpenseStatus::Draft, ExpenseStatus::Approved], true);
    }
}
