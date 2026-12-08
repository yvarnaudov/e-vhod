<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A non-binding poll of the owners of one building (spec: «Анкети»). One answer per unit; the answers are final once given. */
class Survey extends Model
{
    use Auditable, BelongsToTenant, HasUuids, SoftDeletes;

    public const DRAFT = 'draft';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    /** What the owners may see of the result. */
    public const RESULTS_NEVER = 'never';

    public const RESULTS_AFTER_CLOSE = 'after_close';

    public const RESULTS_ALWAYS = 'always';

    protected array $auditEvents = ['created', 'deleted'];

    protected $fillable = [
        'building_id', 'title', 'description', 'anonymous', 'show_results', 'status', 'closes_at', 'published_at', 'closed_at', 'notified_at', 'reminded_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'anonymous' => 'boolean', 'closes_at' => 'datetime', 'published_at' => 'datetime', 'closed_at' => 'datetime',
            'notified_at' => 'datetime', 'reminded_at' => 'datetime',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(SurveyQuestion::class)->orderBy('position');
    }

    public function participations(): HasMany
    {
        return $this->hasMany(SurveyParticipation::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(SurveyAnswer::class);
    }

    /** draft | open | closed: an open survey whose time has run out is closed, even before the hourly command writes it down. */
    public function state(): string
    {
        return $this->status === self::OPEN && $this->closes_at !== null && $this->closes_at->isPast() ? self::CLOSED : $this->status;
    }

    public function isOpen(): bool
    {
        return $this->state() === self::OPEN;
    }

    public function isClosed(): bool
    {
        return $this->state() === self::CLOSED;
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }
}
