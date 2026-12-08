<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case BankTransfer = 'bank_transfer';
    case Cash = 'cash';
    case Card = 'card';
    /** Paid with an ePay.bg / EasyPay number; only the ePay protocol creates these (a person cannot pick it by hand). */
    case Epay = 'epay';
    case Other = 'other';

    public function label(): string
    {
        return __('enums.payment_method.'.$this->value);
    }
}
