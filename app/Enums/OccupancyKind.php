<?php

namespace App\Enums;

enum OccupancyKind: string
{
    case OwnerResident = 'owner_resident';
    case Tenant = 'tenant';
    case Family = 'family';
    case Other = 'other';

    public function label(): string
    {
        return __('enums.occupancy_kind.'.$this->value);
    }
}
