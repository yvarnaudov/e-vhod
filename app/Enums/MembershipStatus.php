<?php

namespace App\Enums;

enum MembershipStatus: string
{
    case Invited = 'invited';
    case Active = 'active';
    case Disabled = 'disabled';

    public function label(): string
    {
        return __('enums.membership_status.'.$this->value);
    }
}
