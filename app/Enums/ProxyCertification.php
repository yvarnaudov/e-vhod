<?php

namespace App\Enums;

enum ProxyCertification: string
{
    case Notary = 'notary';
    case Lawyer = 'lawyer';

    public function label(): string
    {
        return __('enums.proxy_certification.'.$this->value);
    }
}
