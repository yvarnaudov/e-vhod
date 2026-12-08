<?php

namespace App\Domain\Assemblies;

use App\Domain\Fees\Decimals;
use App\Models\Building;
use App\Models\Ownership;
use App\Models\Person;
use Carbon\CarbonInterface;

/**
 * Whether one person owns more than 51 % of the идеални части of a building (ЗУЕС чл. 15, ал. 4). A person's part is the sum, over the
 * units they own now, of the unit's идеални части times their share of it. «One person» is one person record: the same owner entered
 * twice under two names is two people here.
 */
final class DominantOwner
{
    /** @return array{person: Person, micro: int, pct: float}|null */
    public static function in(Building $building, ?CarbonInterface $on = null): ?array
    {
        $on ??= today();
        $total = $building->totalIdealPartsMicro();
        if ($total <= 0) {
            return null;
        }

        $micro = [];
        $ownerships = Ownership::query()
            ->whereHas('unit', fn ($q) => $q->where('building_id', $building->id))
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $on))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $on))
            ->with('unit:id,ideal_parts')->get();

        foreach ($ownerships as $o) {
            $micro[$o->person_id] = ($micro[$o->person_id] ?? 0) + intdiv(Decimals::toScaledInt($o->unit->ideal_parts, 6) * $o->share_numerator, max(1, $o->share_denominator));
        }

        arsort($micro);
        $personId = array_key_first($micro);

        // strictly more than 51 %: exactly 51 % is not enough
        if ($personId === null || 51 * $total >= $micro[$personId] * 100) {
            return null;
        }

        return ['person' => Person::findOrFail($personId), 'micro' => $micro[$personId], 'pct' => round($micro[$personId] / $total * 100, 4)];
    }
}
