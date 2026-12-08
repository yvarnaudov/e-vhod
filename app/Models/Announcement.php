<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Announcement extends Model
{
    use Auditable, BelongsToTenant, HasUuids, SoftDeletes;

    protected array $auditEvents = ['created', 'deleted'];

    protected $fillable = ['building_id', 'entrance_id', 'title', 'body', 'pinned', 'publish_at', 'expires_at', 'notify_by_email', 'emailed_at', 'notified_at', 'created_by'];

    protected function casts(): array
    {
        return ['pinned' => 'boolean', 'notify_by_email' => 'boolean', 'publish_at' => 'datetime', 'expires_at' => 'datetime', 'emailed_at' => 'datetime', 'notified_at' => 'datetime'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function entrance(): BelongsTo
    {
        return $this->belongsTo(Entrance::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(AnnouncementRead::class);
    }

    /** Visible to its audience right now: published (or no date) and not expired. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('publish_at')->orWhere('publish_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** draft-like states for the staff list: scheduled | published | expired. */
    public function state(): string
    {
        return match (true) {
            $this->publish_at !== null && $this->publish_at->isFuture() => 'scheduled',
            $this->expires_at !== null && $this->expires_at->isPast() => 'expired',
            default => 'published',
        };
    }
}
