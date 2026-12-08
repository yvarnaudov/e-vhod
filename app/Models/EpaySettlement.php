<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One bank transfer from ePay, the ePay payments it paid out and the fee ePay kept. */
class EpaySettlement extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['building_id', 'bank_transaction_id', 'gross_minor', 'fee_minor', 'expense_id', 'settled_by'];

    protected function casts(): array
    {
        return ['gross_minor' => 'integer', 'fee_minor' => 'integer'];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
