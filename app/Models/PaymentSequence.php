<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PaymentSequence extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['year', 'last'];
}
