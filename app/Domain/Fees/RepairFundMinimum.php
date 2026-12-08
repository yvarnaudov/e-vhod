<?php

namespace App\Domain\Fees;

use App\Enums\FeeKind;
use App\Models\FeeSchedule;
use App\Support\PlatformSettings;

/**
 * The monthly contribution to the fund «Ремонт и обновяване» is decided by the assembly according to the идеални части, «но не по-малко от
 * един процент от минималната работна заплата за страната» (ЗУЕС чл. 50, ал. 2, т. 1). Read as: no unit's monthly share is below 1 % of the
 * minimum wage. The wage is a platform setting; without it nothing is checked.
 */
final class RepairFundMinimum
{
    /** 1 % of the minimum wage in minor units (rounded half-up), or null while the wage is not set. */
    public static function minimumMinor(): ?int
    {
        $wage = PlatformSettings::minimumWageMinor();

        return $wage === null ? null : FeeCalculator::divRound($wage, 100);
    }

    /**
     * The units whose share of a fund fee is below the minimum, for one period. Only for monthly fees of the repair fund; null when there is nothing to say.
     *
     * @return array{minimum_minor: int, count: int, units: list<string>}|null
     */
    public static function check(FeeSchedule $schedule, string $period, ChargeGenerator $generator): ?array
    {
        $minimum = self::minimumMinor();

        if ($minimum === null || $schedule->kind !== FeeKind::RepairFund || $minimum <= 0) {
            return null;
        }

        $below = collect($generator->preview($schedule, $period))->filter(fn ($row) => $row['amount_minor'] < $minimum);

        return $below->isEmpty() ? null : [
            'minimum_minor' => $minimum,
            'count' => $below->count(),
            'units' => $below->take(8)->map(fn ($row) => $row['unit']->label())->values()->all(),
        ];
    }
}
