<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['name'];

    /** Created for every new tenant (translation keys in lang/bg/expense_categories.php). */
    public const DEFAULTS = [
        'electricity', 'water', 'elevator_maintenance', 'elevator_electricity', 'cleaning',
        'repair', 'insurance', 'manager_fee', 'bank_fees', 'other',
    ];

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'category_id');
    }
}
