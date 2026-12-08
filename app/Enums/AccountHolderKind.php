<?php

namespace App\Enums;

/** In whose name the account is. ЗУЕС чл. 50, ал. 3: the account of the fund «Ремонт и обновяване» is opened in the name of the етажна собственост or of the association. */
enum AccountHolderKind: string
{
    case Property = 'property';       // етажна собственост
    case Association = 'association'; // сдружение на собствениците
    case Other = 'other';             // a person (e.g. the chair, as before 2023) or a firm

    public function label(): string
    {
        return __('enums.account_holder_kind.'.$this->value);
    }

    public function meetsTheLaw(): bool
    {
        return $this !== self::Other;
    }
}
