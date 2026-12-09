<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Domain\Fees\Decimals;
use App\Enums\FundKind;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Building extends Model
{
    use Auditable, BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    protected static function booted(): void
    {
        // Every building starts with a current fund and a "Ремонт и обновяване" fund.
        static::created(function (Building $building) {
            foreach ([[FundKind::Maintenance, 'funds.maintenance'], [FundKind::Repair, 'funds.repair']] as [$kind, $key]) {
                Fund::create([
                    'tenant_id' => $building->tenant_id,
                    'building_id' => $building->getKey(),
                    'name' => __($key),
                    'kind' => $kind,
                    'currency' => $building->tenant()->value('currency') ?? 'EUR',
                ]);
            }
        });
    }

    protected $fillable = [
        'name', 'address', 'city', 'postal_code', 'notes',
        'cadastre_id', 'bulstat', 'board_email', 'registry_code', 'registered_on', 'registry_submitted_on', 'registry_submitted_no', 'professional_manager', 'manager_contract_from', 'manager_contract_to', 'manager_contract_reminded_for', 'assembly_reminded_for', 'registry_reminded_for',
    ];

    protected function casts(): array
    {
        return ['registered_on' => 'date', 'registry_submitted_on' => 'date', 'professional_manager' => 'boolean',
            'manager_contract_from' => 'date', 'manager_contract_to' => 'date', 'manager_contract_reminded_for' => 'date', 'assembly_reminded_for' => 'date', 'registry_reminded_for' => 'date'];
    }

    /** The whole the quorum and the majorities are counted against: the sum of the идеални части of the building's units, in millionths. */
    public function totalIdealPartsMicro(): int
    {
        return (int) $this->units()->pluck('ideal_parts')->sum(fn ($v) => Decimals::toScaledInt($v, 6));
    }

    /** The same as a decimal with six places, e.g. "100.000000". */
    public function totalIdealParts(): string
    {
        return self::microToDecimal($this->totalIdealPartsMicro());
    }

    public static function microToDecimal(int $micro): string
    {
        return intdiv($micro, 1_000_000).'.'.str_pad((string) ($micro % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * The last day of a professional manager's contract as the law counts it: it is made for up to two years, a longer one counts as two (ЗУЕС чл. 19, ал. 8),
     * and one with an automatic renewal is void in that clause. Null while the dates are not entered.
     */
    public function managerContractEndsOn(): ?CarbonImmutable
    {
        if (! $this->professional_manager || $this->manager_contract_to === null) {
            return null;
        }

        $end = CarbonImmutable::instance($this->manager_contract_to)->startOfDay();

        return $this->manager_contract_from === null ? $end : min($end, CarbonImmutable::instance($this->manager_contract_from)->startOfDay()->addYears(2));
    }

    public function entrances(): HasMany
    {
        return $this->hasMany(Entrance::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }

    public function officers(): HasMany
    {
        return $this->hasMany(BuildingOfficer::class);
    }

    public function funds(): HasMany
    {
        return $this->hasMany(Fund::class);
    }
}
