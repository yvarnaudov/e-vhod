<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\AccountHolderKind;
use App\Support\Iban;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankAccount extends Model
{
    use Auditable, BelongsToTenant, HasFactory, HasUuids;

    /** Mirrors the column defaults so a freshly created account works without reloading. */
    protected $attributes = ['parser_key' => 'generic_csv', 'currency' => 'EUR', 'opening_balance_minor' => 0];

    protected $fillable = [
        'building_id', 'bank_name', 'iban', 'bic', 'account_holder', 'holder_kind', 'currency', 'is_default', 'opening_balance_minor',
        'opening_balance_on', 'parser_key',
    ];

    protected function casts(): array
    {
        return ['holder_kind' => AccountHolderKind::class, 'is_default' => 'boolean', 'opening_balance_minor' => 'integer', 'opening_balance_on' => 'date'];
    }

    public function setIbanAttribute(string $value): void
    {
        $this->attributes['iban'] = Iban::normalize($value);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }

    /** Opening balance plus every imported transaction (ignored ones are still real bank movements). */
    public function balanceMinor(): int
    {
        return $this->opening_balance_minor + (int) $this->transactions()->sum('amount_minor');
    }
}
