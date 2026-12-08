<?php

namespace App\Domain\Assemblies;

final readonly class QuorumResult
{
    public function __construct(public int $presentMicro, public int $totalMicro, public int $requiredBp, public bool $reached) {}

    /** Share of present идеални части, 0–100. */
    public function percent(): float
    {
        return $this->totalMicro > 0 ? $this->presentMicro / $this->totalMicro * 100 : 0.0;
    }
}
