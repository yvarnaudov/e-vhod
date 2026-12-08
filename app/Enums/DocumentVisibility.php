<?php

namespace App\Enums;

/** Who may see a document. Staff (anyone with documents.view who is not a portal user) sees everything. */
enum DocumentVisibility: string
{
    case Staff = 'staff';
    case Owners = 'owners';
    case Residents = 'residents';

    public function label(): string
    {
        return __('enums.document_visibility.'.$this->value);
    }

    /** @return list<string> the visibility values a portal role (owner / resident) may see */
    public static function forPortalRole(string $roleKey): array
    {
        return match ($roleKey) {
            'owner' => [self::Owners->value, self::Residents->value],
            'resident' => [self::Residents->value],
            default => [],
        };
    }
}
