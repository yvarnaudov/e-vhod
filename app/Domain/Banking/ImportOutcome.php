<?php

namespace App\Domain\Banking;

use App\Models\BankImportBatch;

final readonly class ImportOutcome
{
    public function __construct(public ?BankImportBatch $batch, public ParseResult $parsed, public int $new, public int $duplicates) {}
}
