<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\SearchableInTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Person extends Model
{
    use Auditable, BelongsToTenant, HasFactory, HasUuids, SearchableInTenant, SoftDeletes;

    protected array $auditIgnore = ['anonymised_at'];

    protected array $auditMask = ['phone', 'email', 'address', 'notes'];

    protected $table = 'persons';

    protected $fillable = ['name', 'phone', 'email', 'address', 'notes', 'gdpr_consent_at'];

    protected function casts(): array
    {
        return ['gdpr_consent_at' => 'datetime'];
    }

    protected function searchableText(): array
    {
        return ['name' => $this->name, 'email' => $this->email, 'phone' => $this->phone];
    }

    /** The login linked to this person (portal account), if any. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ownerships(): HasMany
    {
        return $this->hasMany(Ownership::class);
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(Occupancy::class);
    }
}
