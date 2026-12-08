<?php

namespace App\Domain\Banking;

final class ParseResult
{
    /** @var list<ParsedTransaction> */
    public array $rows = [];

    /** @var list<array{line: int, message: string}> */
    public array $errors = [];

    public ?string $fileError = null;
}
