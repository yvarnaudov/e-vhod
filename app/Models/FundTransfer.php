<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class FundTransfer extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['building_id', 'from_fund_id', 'to_fund_id', 'amount_minor', 'occurred_on', 'reason', 'created_by'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'occurred_on' => 'date'];
    }
}
