<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PlanEntitlement extends Model
{
    use HasUuids;

    protected $fillable = ['plan_id', 'key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
