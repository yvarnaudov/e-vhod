<?php

namespace App\Domain\Fees;

use App\Enums\CalcMethod;

/**
 * Pure fee maths. All amounts are integer minor units, so results are exact and reproducible.
 *
 * Per-unit methods multiply a rate; "split" methods distribute a TOTAL over the units by weight.
 * For split methods every share is rounded half-up and the rounding difference is added to the unit
 * with the largest weight (ties: first in the given order), so the shares always sum to the total.
 */
class FeeCalculator
{
    /**
     * @param  list<UnitFacts>  $units
     * @return array<string, int> unit id => amount in minor units
     */
    public function calculate(CalcMethod $method, int $amountMinor, array $units): array
    {
        return match ($method) {
            CalcMethod::FixedPerUnit => $this->perUnit($units, fn (UnitFacts $u) => $amountMinor),
            CalcMethod::FixedPerResident => $this->perUnit($units, fn (UnitFacts $u) => $amountMinor * $u->residents),
            // amount is "per m²": minor × hundredths / 100
            CalcMethod::PerArea => $this->perUnit($units, fn (UnitFacts $u) => self::divRound($amountMinor * $u->areaHundredths, 100)),
            CalcMethod::SplitEqual => $this->split($units, $amountMinor, fn (UnitFacts $u) => 1),
            CalcMethod::SplitByResidents => $this->split($units, $amountMinor, fn (UnitFacts $u) => $u->residents),
            CalcMethod::SplitByArea => $this->split($units, $amountMinor, fn (UnitFacts $u) => $u->areaHundredths),
            CalcMethod::SplitByIdealParts => $this->split($units, $amountMinor, fn (UnitFacts $u) => $u->idealPartsMicro),
        };
    }

    /** @param list<UnitFacts> $units */
    private function perUnit(array $units, callable $amount): array
    {
        $result = [];
        foreach ($units as $unit) {
            $result[$unit->id] = $amount($unit);
        }

        return $result;
    }

    /** @param list<UnitFacts> $units */
    private function split(array $units, int $total, callable $weight): array
    {
        $result = array_fill_keys(array_map(fn (UnitFacts $u) => $u->id, $units), 0);
        $weights = [];
        foreach ($units as $unit) {
            $weights[$unit->id] = max(0, $weight($unit));
        }

        $sum = array_sum($weights);
        if ($units === [] || $sum === 0) {
            return $result; // nothing to distribute over (e.g. split by residents with nobody living there)
        }

        foreach ($weights as $id => $w) {
            $result[$id] = self::divRound($total * $w, $sum);
        }

        $difference = $total - array_sum($result);
        if ($difference !== 0) {
            $largest = array_key_first(array_filter($weights, fn ($w) => $w === max($weights)));
            $result[$largest] += $difference;
        }

        return $result;
    }

    /** Integer division rounded half away from zero; $denominator > 0. */
    public static function divRound(int $numerator, int $denominator): int
    {
        $sign = $numerator < 0 ? -1 : 1;

        return $sign * intdiv(2 * abs($numerator) + $denominator, 2 * $denominator);
    }
}
