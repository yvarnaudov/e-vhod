<?php

namespace App\Enums;

enum AppliesTo: string
{
    case AllUnits = 'all_units';
    case UnitTypes = 'unit_types';
    case Entrances = 'entrances';
    case Units = 'units';

    public function label(): string
    {
        return __('enums.applies_to.'.$this->value);
    }
}
