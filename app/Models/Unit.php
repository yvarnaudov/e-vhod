<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Domain\Epay\PaymentCode;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\SearchableInTenant;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Unit extends Model
{
    use Auditable, BelongsToTenant, HasFactory, HasUuids, SearchableInTenant, SoftDeletes;

    protected array $auditIgnore = ['payment_code'];

    /** Every unit gets the number it is paid under at an EasyPay desk, whether or not the building uses ePay yet. */
    protected static function booted(): void
    {
        static::creating(function (Unit $unit) {
            $unit->payment_code ??= PaymentCode::uniqueFor($unit->building_id);
        });
    }

    protected function searchableText(): array
    {
        return ['number' => $this->number];
    }

    protected $fillable = [
        'building_id', 'entrance_id', 'unit_type_id', 'number', 'floor', 'area',
        'ideal_parts', 'cadastre_id', 'resident_count_override', 'fee_multiplier', 'fee_multiplier_note', 'declaration_filed_on', 'notes',
    ];

    protected function casts(): array
    {
        return ['area' => 'decimal:2', 'ideal_parts' => 'decimal:6', 'fee_multiplier' => 'integer', 'declaration_filed_on' => 'date'];
    }

    /** A blank multiplier means the normal rate (×1); the column is never null. */
    protected function feeMultiplier(): Attribute
    {
        return Attribute::set(fn ($value) => (int) ($value ?: 1));
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function entrance(): BelongsTo
    {
        return $this->belongsTo(Entrance::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(UnitType::class, 'unit_type_id');
    }

    /**
     * More than one person owns the unit now. The assembly gives such a unit ONE voice (ЗУЕС чл. 17, ал. 1 gives the right to vote to each owner by
     * his or her part): a simplification the system warns about wherever it matters. Needs `ownerships` loaded.
     */
    public function isCoOwned(): bool
    {
        return $this->ownerships->filter->isActive()->pluck('person_id')->unique()->count() > 1;
    }

    public function ownerships(): HasMany
    {
        return $this->hasMany(Ownership::class);
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(Occupancy::class);
    }

    public function animals(): HasMany
    {
        return $this->hasMany(Animal::class);
    }

    public function absences(): HasMany
    {
        return $this->hasMany(UnitAbsence::class);
    }

    /** Residents counted for per-person fees: the manual override, else active occupancies. */
    public function residentCount(): int
    {
        return $this->resident_count_override
            ?? $this->occupancies()->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today()))->count();
    }

    /** "Апартамент 12 (вх. А)". Needs `type` (and `entrance`) loaded to avoid lazy loading. */
    public function label(): string
    {
        return trim(($this->type?->name ?? '').' '.$this->number.($this->entrance ? ' (вх. '.$this->entrance->name.')' : ''));
    }
}
