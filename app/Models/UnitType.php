<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class UnitType extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['code', 'name'];

    /** Default types created for every new tenant: code => translation key. */
    public const DEFAULTS = [
        'apartment', 'maisonette', 'studio', 'shop', 'office', 'garage', 'parking', 'cellar', 'attic', 'other',
    ];
}
