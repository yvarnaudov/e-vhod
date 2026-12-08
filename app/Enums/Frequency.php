<?php

namespace App\Enums;

enum Frequency: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';
    case OneOff = 'one_off';

    public function label(): string
    {
        return __('enums.frequency.'.$this->value);
    }
}
