<?php

namespace App\Enums;

enum AssemblyType: string
{
    case Regular = 'regular';
    case Extraordinary = 'extraordinary';

    public function label(): string
    {
        return __('enums.assembly_type.'.$this->value);
    }
}
