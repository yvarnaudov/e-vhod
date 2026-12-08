<?php

namespace App\Domain\Assemblies;

/** Pure maths on integers ("micro" = идеални части × 1 000 000, "bp" = percent × 100), so results are exact. */
class QuorumCalculator
{
    /**
     * The assembly is lawful when AT LEAST $requiredBp of all идеални части are present (ЗУЕС чл. 15: "най-малко 51 на сто", "не по-малко от 26 на сто").
     * $requiredBp = 0 means no quorum is needed (repeat session).
     */
    public function evaluate(int $presentMicro, int $totalMicro, int $requiredBp): QuorumResult
    {
        $reached = $requiredBp === 0 || ($totalMicro > 0 && $presentMicro * 10_000 >= $requiredBp * $totalMicro);

        return new QuorumResult($presentMicro, $totalMicro, $requiredBp, $reached);
    }
}
