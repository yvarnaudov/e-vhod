<?php

namespace App\Models;

use App\Enums\FundKind;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Fund extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['building_id', 'name', 'kind', 'opening_balance_minor', 'currency'];

    protected function casts(): array
    {
        return ['kind' => FundKind::class, 'opening_balance_minor' => 'integer'];
    }

    /** Opening balance plus the net of the append-only ledger, in minor units. */
    public function balanceMinor(): int
    {
        return $this->opening_balance_minor + (int) FundTransaction::where('fund_id', $this->id)
            ->selectRaw("coalesce(sum(case when direction = 'in' then amount_minor else -amount_minor end), 0) as b")->value('b');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }
}
