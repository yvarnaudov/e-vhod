<?php

namespace App\Domain\Banking;

use Carbon\CarbonImmutable;

final readonly class ParsedTransaction
{
    public function __construct(
        public int $line,
        public CarbonImmutable $date,
        public int $amountMinor,       // + incoming, - outgoing, in the account's currency
        public ?string $counterparty,
        public ?string $counterpartyIban,
        public string $reference,
        public ?string $externalId,
    ) {}
}
