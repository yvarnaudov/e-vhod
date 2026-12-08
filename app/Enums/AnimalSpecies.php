<?php

namespace App\Enums;

enum AnimalSpecies: string
{
    case Dog = 'dog';
    case Cat = 'cat';
    case Other = 'other';

    public function label(): string
    {
        return __('enums.animal_species.'.$this->value);
    }
}
