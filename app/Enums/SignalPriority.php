<?php

namespace App\Enums;

enum SignalPriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';

    public function label(): string
    {
        return __('enums.signal_priority.'.$this->value);
    }
}
