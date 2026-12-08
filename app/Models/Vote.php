<?php

namespace App\Models;

use App\Enums\VoteChoice;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Vote extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['agenda_item_id', 'unit_id', 'choice', 'ideal_parts_snapshot', 'recorded_by', 'recorded_via', 'declaration_id'];

    protected function casts(): array
    {
        return ['choice' => VoteChoice::class, 'ideal_parts_snapshot' => 'decimal:6'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AgendaItem::class, 'agenda_item_id');
    }
}
