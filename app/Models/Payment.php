<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\PaymentMethod;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected array $auditIgnore = ['unallocated_minor'];

    protected $fillable = [
        'building_id', 'unit_id', 'payer_person_id', 'bank_account_id', 'bank_transaction_id', 'epay_settlement_id', 'amount_minor', 'unallocated_minor', 'currency', 'method', 'received_on',
        'receipt_number', 'reference', 'note', 'recorded_by', 'voided_at', 'void_reason', 'voided_by',
    ];

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'amount_minor' => 'integer',
            'unallocated_minor' => 'integer',
            'received_on' => 'date',
            'voided_at' => 'datetime',
        ];
    }

    public function isVoid(): bool
    {
        return $this->voided_at !== null;
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'payer_person_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function epaySettlement(): BelongsTo
    {
        return $this->belongsTo(EpaySettlement::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }
}
