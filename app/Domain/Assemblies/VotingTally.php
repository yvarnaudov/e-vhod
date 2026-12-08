<?php

namespace App\Domain\Assemblies;

use App\Enums\DecisionType;

/**
 * Decides an agenda item from the weighted votes (ЗУЕС чл. 17). Pure integer maths:
 *  - majority_of_present:   for > majorityBp of the идеални части PRESENT at the meeting (ал. 3, the default)
 *  - majority_of_all:       for > majorityBp of ALL идеални части (ал. 2, т. 6, 7)
 *  - fifty_one_of_all:      for ≥ 51% of ALL идеални части (ал. 2, т. 5, 8)
 *  - three_quarters_of_all: for ≥ 75% of ALL идеални части (ал. 2, т. 3, 4)
 *  - unanimous:             for = ALL идеални части (ал. 2, т. 1)
 *  - removal_from_building: for ≥ 75% of ALL идеални части MINUS those of the person it is about, who does not vote (ал. 2, т. 2)
 *  - two_thirds_of_all:     legacy, for ≥ 2/3 of ALL идеални части
 * Some decisions also need MORE THAN HALF OF THE OBJECTS (ал. 7): pass `$totalUnits` (all objects of the building) and `$forUnits`.
 * An item is "pending" while the missing votes of units that attend could still change the outcome.
 */
class VotingTally
{
    public function evaluate(
        DecisionType $type, int $forMicro, int $againstMicro, int $abstainMicro, int $presentMicro, int $totalMicro, int $majorityBp = 5000,
        ?int $forUnits = null, ?int $totalUnits = null, int $remainingUnits = 0,
        int $excludedMicro = 0, int $excludedPresentMicro = 0, int $absenteeMicro = 0, int $stillCountingMicro = 0,
    ): TallyResult {
        // The person a removal is about is neither counted in the base nor among those who still may vote.
        $totalMicro = $type === DecisionType::RemovalFromBuilding ? max(0, $totalMicro - $excludedMicro) : $totalMicro;
        $presentMicro = $type === DecisionType::RemovalFromBuilding ? max(0, $presentMicro - $excludedPresentMicro) : $presentMicro;

        $base = $type === DecisionType::MajorityOfPresent ? $presentMicro : $totalMicro;
        $remaining = max(0, $presentMicro - ($forMicro + $againstMicro + $abstainMicro - $absenteeMicro)) + $stillCountingMicro; // units that may still vote: attending ones that have not, and — while declarations are accepted — absent ones

        $status = match (true) {
            ! $type->isVoted() => TallyResult::ADOPTED, // informational: nothing to decide
            $this->passes($type, $forMicro, $presentMicro, $totalMicro, $majorityBp, $forUnits, $totalUnits) => TallyResult::ADOPTED,
            ! $this->passes($type, $forMicro + $remaining, $presentMicro, $totalMicro, $majorityBp, $forUnits === null ? null : $forUnits + $remainingUnits, $totalUnits) => TallyResult::REJECTED, // cannot be reached any more
            default => TallyResult::PENDING,
        };

        return new TallyResult($status, $forMicro, $againstMicro, $abstainMicro, $base, $totalUnits === null ? null : $forUnits, $totalUnits);
    }

    private function passes(DecisionType $type, int $forMicro, int $presentMicro, int $totalMicro, int $majorityBp, ?int $forUnits, ?int $totalUnits): bool
    {
        $byParts = match ($type) {
            DecisionType::MajorityOfPresent => $presentMicro > 0 && $forMicro * 10_000 > $majorityBp * $presentMicro,
            DecisionType::MajorityOfAll => $totalMicro > 0 && $forMicro * 10_000 > $majorityBp * $totalMicro,
            DecisionType::FiftyOneOfAll => $totalMicro > 0 && $forMicro * 100 >= 51 * $totalMicro,
            DecisionType::ThreeQuartersOfAll, DecisionType::RemovalFromBuilding => $totalMicro > 0 && $forMicro * 4 >= $totalMicro * 3,
            DecisionType::TwoThirdsOfAll => $totalMicro > 0 && $forMicro * 3 >= $totalMicro * 2,
            DecisionType::Unanimous => $totalMicro > 0 && $forMicro >= $totalMicro,
            DecisionType::Informational => true,
        };

        // the second condition of чл. 17, ал. 7: more than half of the number of objects
        return $byParts && ($totalUnits === null || ($totalUnits > 0 && ($forUnits ?? 0) * 2 > $totalUnits));
    }
}
