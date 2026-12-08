<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A bill sent to ePay.bg when an owner presses «Плати с ePay» in the portal (WEB API). `number` is ePay's INVOICE. */
class EpayInvoice extends Model
{
    use BelongsToTenant, HasUuids;

    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const DENIED = 'denied';

    public const EXPIRED = 'expired';

    protected $fillable = [
        'building_id', 'epay_merchant_id', 'unit_id', 'user_id', 'number', 'amount_minor', 'currency', 'description', 'expires_at',
        'status', 'paid_at', 'stan', 'bcode', 'payment_id',
    ];

    protected function casts(): array
    {
        return ['number' => 'integer', 'amount_minor' => 'integer', 'expires_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(EpayMerchant::class, 'epay_merchant_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
