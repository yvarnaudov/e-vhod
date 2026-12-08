<?php

namespace App\Domain\Portal;

use App\Enums\OfficerPosition;
use App\Models\BuildingOfficer;
use App\Models\User;

/** Whom an owner or resident may call about their building. */
class BuildingContacts
{
    /**
     * The person to contact in each of the user's buildings: the house manager, else the manager, else the chairman — someone currently in office
     * with a phone or an e-mail on their card. Only what is on that card is shown (name, position, phone, e-mail).
     *
     * @return list<array{building: string, position: string, name: string, phone: ?string, email: ?string}>
     */
    public static function for(User $user): array
    {
        $order = [OfficerPosition::HouseManager->value => 0, OfficerPosition::Manager->value => 1, OfficerPosition::Chairman->value => 2];
        $inOffice = fn ($q) => $q->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', today()))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today()));

        return BuildingOfficer::whereIn('building_id', PortalAccess::for($user)->buildingIds())->whereIn('position', array_keys($order))->where($inOffice)
            ->with(['building:id,name', 'person:id,name,phone,email,anonymised_at'])->get()
            ->filter(fn (BuildingOfficer $o) => $o->person && $o->person->anonymised_at === null && ($o->person->phone || $o->person->email))
            ->sortBy(fn (BuildingOfficer $o) => $order[$o->position->value])
            ->unique('building_id')->sortBy(fn (BuildingOfficer $o) => $o->building->name)
            ->map(fn (BuildingOfficer $o) => [
                'building' => $o->building->name, 'position' => $o->position->label(), 'name' => $o->person->name, 'phone' => $o->person->phone, 'email' => $o->person->email,
            ])->values()->all();
    }
}
