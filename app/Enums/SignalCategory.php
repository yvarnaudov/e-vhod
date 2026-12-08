<?php

namespace App\Enums;

enum SignalCategory: string
{
    case Elevator = 'elevator';
    case Lighting = 'lighting';
    case Leak = 'leak';
    case Cleaning = 'cleaning';
    case Noise = 'noise';
    case CommonDamage = 'common_damage';
    case Other = 'other';

    public function label(): string
    {
        return __('enums.signal_category.'.$this->value);
    }
}
