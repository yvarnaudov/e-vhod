<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use Auditable, BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    protected array $auditMask = ['phone', 'email'];

    protected $fillable = ['name', 'eik', 'contact_person', 'phone', 'email', 'address', 'notes'];

    /** What the forms that manage suppliers in a window (expense, contract) are given: every supplier, with the fields to edit. */
    public static function options(): Collection
    {
        return static::orderBy('name')->get(['id', 'name', 'eik', 'contact_person', 'phone', 'email', 'address', 'notes']);
    }
}
