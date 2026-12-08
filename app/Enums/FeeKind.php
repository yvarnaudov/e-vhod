<?php

namespace App\Enums;

enum FeeKind: string
{
    case Maintenance = 'maintenance';
    case RepairFund = 'repair_fund';
    case Elevator = 'elevator';
    case Cleaning = 'cleaning';
    case ElectricityCommon = 'electricity_common';
    case Special = 'special';
    case Custom = 'custom';

    /** Management and maintenance of the common parts: ЗУЕС чл. 51 says how these costs are split. */
    public function isManagementCost(): bool
    {
        return in_array($this, [self::Maintenance, self::Elevator, self::Cleaning, self::ElectricityCommon], true);
    }

    /**
     * The methods the law allows for this kind of fee. Management and maintenance (чл. 51, ал. 1 and 9): per person, by идеални части
     * or equally per unit — never by area. The monthly fund «Ремонт и обновяване» follows the идеални части (чл. 50, ал. 2, т. 1).
     * Extraordinary and other fees are not regulated here.
     *
     * @return list<CalcMethod>
     */
    public function allowedMethods(): array
    {
        return match (true) {
            $this->isManagementCost() => [CalcMethod::FixedPerResident, CalcMethod::SplitByResidents, CalcMethod::SplitByIdealParts, CalcMethod::FixedPerUnit, CalcMethod::SplitEqual],
            $this === self::RepairFund => [CalcMethod::SplitByIdealParts],
            default => CalcMethod::cases(),
        };
    }

    /** Per person is the law's default; any other way to split management costs needs a decision of the assembly (чл. 51, ал. 9; чл. 17, ал. 2, т. 8). */
    public function requiresDecision(CalcMethod $method): bool
    {
        return $this->isManagementCost() && ! $method->isPerPerson();
    }

    public function label(): string
    {
        return __('enums.fee_kind.'.$this->value);
    }
}
