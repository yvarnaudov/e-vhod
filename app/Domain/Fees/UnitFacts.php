<?php

namespace App\Domain\Fees;

/** The facts about a unit a fee calculation needs, already as exact integers. */
final readonly class UnitFacts
{
    public function __construct(
        public string $id,
        public int $areaHundredths,      // m² × 100
        public int $idealPartsMicro,     // идеални части × 1_000_000
        public int $residents,
    ) {}
}
