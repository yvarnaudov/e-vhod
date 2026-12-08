<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A payment ePay told us about. One row per (merchant, TID): a repeated notification finds its row and is answered 94. */
class EpayNotification extends Model
{
    use BelongsToTenant, HasUuids;

    public const APPLIED = 'applied';

    /** The number matched no unit: the money is real, a person must say whose it is. */
    public const UNMATCHED = 'unmatched';

    protected $fillable = [
        'building_id', 'epay_merchant_id', 'tid', 'type', 'idn', 'amount_minor', 'paid_at', 'invoices', 'status', 'unit_id', 'payment_id', 'payload',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'paid_at' => 'datetime', 'payload' => 'array'];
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
