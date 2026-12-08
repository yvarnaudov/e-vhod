<?php

namespace App\Enums;

enum OfficerPosition: string
{
    case Chairman = 'chairman';
    case BoardMember = 'board_member';
    case Manager = 'manager';
    case HouseManager = 'house_manager';
    case Controller = 'controller';
    case Cashier = 'cashier';

    public function label(): string
    {
        return __('enums.officer_position.'.$this->value);
    }
}
