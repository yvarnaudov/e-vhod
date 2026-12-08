<?php

namespace App\Enums;

enum CalcMethod: string
{
    case FixedPerUnit = 'fixed_per_unit';
    case FixedPerResident = 'fixed_per_resident';
    case PerArea = 'per_area';
    case SplitEqual = 'split_equal';
    case SplitByResidents = 'split_by_residents';
    case SplitByArea = 'split_by_area';
    case SplitByIdealParts = 'split_by_ideal_parts';

    public function label(): string
    {
        return __('enums.calc_method.'.$this->value);
    }

    /** Charged per person: the number of people decides (ЗУЕС чл. 51, ал. 1 and 9, т. 1). */
    public function isPerPerson(): bool
    {
        return in_array($this, [self::FixedPerResident, self::SplitByResidents], true);
    }

    /** Split methods treat the amount as a TOTAL for the building; the others as a rate. */
    public function isSplit(): bool
    {
        return in_array($this, [self::SplitEqual, self::SplitByResidents, self::SplitByArea, self::SplitByIdealParts], true);
    }
}
