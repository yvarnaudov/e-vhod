<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The building's account at ePay.bg. The secret never leaves the server: it is encrypted at rest and hidden from serialisation. */
class EpayMerchant extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    /** A change of the secret is journalled, its value never. */
    protected array $auditMask = ['secret'];

    protected $fillable = ['building_id', 'merchant_id', 'display_name', 'secret', 'bank_account_id', 'active'];

    public function auditLabel(): ?string
    {
        return $this->merchant_id;
    }

    protected $hidden = ['secret'];

    /** A merchant of demo.epay.bg: its client number starts with "D", and it sets the notification address itself in its profile. */
    public function isDemo(): bool
    {
        return str_starts_with($this->merchant_id, 'D');
    }

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'active' => 'boolean'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }
}
