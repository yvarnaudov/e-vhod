<?php

namespace App\Enums;

enum ProxyForm: string
{
    case Oral = 'oral';
    case Written = 'written';
    case Electronic = 'electronic';

    public function label(): string
    {
        return __('enums.proxy_form.'.$this->value);
    }
}
