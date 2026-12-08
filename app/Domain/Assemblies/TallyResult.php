<?php

namespace App\Domain\Assemblies;

final readonly class TallyResult
{
    public const ADOPTED = 'adopted';

    public const REJECTED = 'rejected';

    public const PENDING = 'pending';

    public function __construct(
        public string $status,
        public int $forMicro,
        public int $againstMicro,
        public int $abstainMicro,
        public int $baseMicro,
        /** Only when the item also needs a majority of the objects (чл. 17, ал. 7): objects that voted for, and all objects of the building. */
        public ?int $forUnits = null,
        public ?int $totalUnits = null,
    ) {}

    private function pct(int $micro): float
    {
        return $this->baseMicro > 0 ? $micro / $this->baseMicro * 100 : 0.0;
    }

    public function forPct(): float
    {
        return $this->pct($this->forMicro);
    }

    public function againstPct(): float
    {
        return $this->pct($this->againstMicro);
    }

    public function abstainPct(): float
    {
        return $this->pct($this->abstainMicro);
    }
}
