<?php

namespace App\Models;

use App\Enums\SignalCategory;
use App\Enums\SignalPriority;
use App\Enums\SignalStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Signal extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $fillable = [
        'building_id', 'unit_id', 'reporter_person_id', 'reported_by_user_id', 'category', 'title', 'description', 'location', 'priority', 'status',
        'assigned_to_user_id', 'supplier_id', 'resolved_at',
    ];

    protected $attributes = ['priority' => 'normal', 'status' => 'new'];

    protected function casts(): array
    {
        return ['category' => SignalCategory::class, 'priority' => SignalPriority::class, 'status' => SignalStatus::class, 'resolved_at' => 'datetime'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'reporter_person_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function comments(): HasMany
    {
        return $this->hasMany(SignalComment::class)->orderBy('created_at');
    }
}
