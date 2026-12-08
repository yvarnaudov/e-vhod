<?php

namespace App\Enums;

enum ExpenseStatus: string
{
    case Draft = 'draft';        // waiting for approval
    case Approved = 'approved';  // approved, not paid yet
    case Paid = 'paid';
    case Void = 'void';

    public function label(): string
    {
        return __('enums.expense_status.'.$this->value);
    }
}
