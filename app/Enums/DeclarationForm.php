<?php

namespace App\Enums;

enum DeclarationForm: string
{
    case Paper = 'paper';
    case Electronic = 'electronic';

    public function label(): string
    {
        return __('enums.declaration_form.'.$this->value);
    }
}
