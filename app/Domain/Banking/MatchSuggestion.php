<?php

namespace App\Domain\Banking;

final readonly class MatchSuggestion
{
    /** @param list<string> $reasons translation keys (lang/bg/bank.php → reasons) */
    public function __construct(public string $unitId, public string $confidence, public array $reasons) {}
}
