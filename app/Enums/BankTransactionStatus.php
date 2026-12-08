<?php

namespace App\Enums;

enum BankTransactionStatus: string
{
    case Unmatched = 'unmatched';
    case Matched = 'matched';
    case Ignored = 'ignored';

    public function label(): string
    {
        return __('enums.bank_status.'.$this->value);
    }
}
