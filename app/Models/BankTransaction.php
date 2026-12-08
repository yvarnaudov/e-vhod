<?php

namespace App\Models;

use App\Enums\BankTransactionStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankTransaction extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = [
        'bank_account_id', 'import_batch_id', 'booked_on', 'amount_minor', 'currency', 'counterparty_name', 'counterparty_iban',
        'reference', 'external_id', 'fingerprint', 'status', 'matched_payment_id', 'matched_expense_id',
    ];

    protected function casts(): array
    {
        return ['status' => BankTransactionStatus::class, 'booked_on' => 'date', 'amount_minor' => 'integer'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function isIncoming(): bool
    {
        return $this->amount_minor > 0;
    }
}
