<?php

namespace App\Enums;

enum VoteChoice: string
{
    case For = 'for';
    case Against = 'against';
    case Abstain = 'abstain';

    public function label(): string
    {
        return __('enums.vote_choice.'.$this->value);
    }
}
