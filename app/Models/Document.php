<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\DocumentCategory;
use App\Enums\DocumentVisibility;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\SearchableInTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Document extends Model
{
    use Auditable, BelongsToTenant, HasUuids, SearchableInTenant;

    protected array $auditIgnore = ['path'];

    /** What a document can be attached to: type key => model class. */
    public const TARGETS = ['assembly' => Assembly::class, 'signal' => Signal::class, 'contract' => Contract::class, 'expense' => Expense::class, 'passport' => TechnicalPassport::class];

    protected $fillable = [
        'building_id', 'documentable_type', 'documentable_id', 'name', 'category', 'visibility', 'path', 'original_name', 'mime', 'size', 'uploaded_by',
    ];

    protected function casts(): array
    {
        return ['category' => DocumentCategory::class, 'visibility' => DocumentVisibility::class, 'size' => 'integer'];
    }

    protected function searchableText(): array
    {
        return ['name' => $this->name, 'original_name' => $this->original_name];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Documents attached to a given record. */
    public function scopeAttachedTo(Builder $query, string $type, string $id): Builder
    {
        return $query->where('documentable_type', $type)->where('documentable_id', $id);
    }

    /** Documents a user may see, given the visibility values allowed for them (null = all). @param list<string>|null $visibilities */
    public function scopeVisibleIn(Builder $query, ?array $visibilities): Builder
    {
        return $visibilities === null ? $query : $query->whereIn('visibility', $visibilities);
    }

    public function sizeLabel(): string
    {
        return $this->size >= 1_048_576 ? number_format($this->size / 1_048_576, 1, ',', '').' MB' : max(1, (int) round($this->size / 1024)).' KB';
    }
}
