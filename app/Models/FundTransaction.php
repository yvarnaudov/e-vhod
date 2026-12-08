<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only: rows are never updated or deleted; corrections are new, opposite rows. */
class FundTransaction extends Model
{
    use BelongsToTenant, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['building_id', 'fund_id', 'direction', 'amount_minor', 'occurred_on', 'source_type', 'source_id', 'description'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'occurred_on' => 'date'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('The fund ledger is append-only.'));
        static::deleting(fn () => throw new \LogicException('The fund ledger is append-only.'));
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }
}
