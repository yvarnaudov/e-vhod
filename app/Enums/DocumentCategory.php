<?php

namespace App\Enums;

enum DocumentCategory: string
{
    case Protocol = 'protocol';
    case Contract = 'contract';
    case Invoice = 'invoice';
    case Photo = 'photo';
    case Regulation = 'regulation';
    case TechnicalPassport = 'technical_passport';
    case Other = 'other';

    public function label(): string
    {
        return __('enums.document_category.'.$this->value);
    }
}
