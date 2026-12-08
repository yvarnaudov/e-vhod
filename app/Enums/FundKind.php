<?php

namespace App\Enums;

enum FundKind: string
{
    case Maintenance = 'maintenance';
    case Repair = 'repair';
    case Custom = 'custom';

    public function label(): string
    {
        return __('enums.fund_kind.'.$this->value);
    }
}
