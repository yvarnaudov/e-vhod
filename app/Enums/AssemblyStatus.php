<?php

namespace App\Enums;

enum AssemblyStatus: string
{
    case Draft = 'draft';
    case Invited = 'invited';
    case Held = 'held';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __('enums.assembly_status.'.$this->value);
    }
}
