<?php

namespace App\Enums;

enum ChargeStatus: string
{
    case Open = 'open';
    case Partial = 'partial';
    case Paid = 'paid';
    case Void = 'void';

    public function label(): string
    {
        return __('enums.charge_status.'.$this->value);
    }
}
