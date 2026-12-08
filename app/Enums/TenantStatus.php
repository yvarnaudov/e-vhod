<?php

namespace App\Enums;

enum TenantStatus: string
{
    case Active = 'active';
    case Trial = 'trial';
    case Suspended = 'suspended';

    public function label(): string
    {
        return __('enums.tenant_status.'.$this->value);
    }
}
