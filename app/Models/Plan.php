<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasUuids;

    protected $fillable = ['code', 'name', 'price_minor', 'currency', 'interval', 'billing_unit', 'is_public', 'sort'];

    protected function casts(): array
    {
        return ['is_public' => 'boolean'];
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(PlanEntitlement::class);
    }

    public static function free(): self
    {
        return static::where('code', 'free')->firstOrFail();
    }
}
