<?php

namespace App\Enums;

enum ProxyKind: string
{
    case Owner = 'owner';
    case Household = 'household';
    case Representative = 'representative';
    case ThirdParty = 'third_party';

    public function label(): string
    {
        return __('enums.proxy_kind.'.$this->value);
    }
}
