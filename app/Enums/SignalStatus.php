<?php

namespace App\Enums;

enum SignalStatus: string
{
    case New = 'new';
    case Acknowledged = 'acknowledged';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return __('enums.signal_status.'.$this->value);
    }

    /** Still needs work. */
    public function isOpen(): bool
    {
        return in_array($this, [self::New, self::Acknowledged, self::InProgress], true);
    }
}
