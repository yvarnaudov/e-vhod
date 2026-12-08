<?php

namespace App\Domain\Import;

class ImportPreview
{
    public ?string $fileError = null;

    /** @var list<array{line: int, errors: list<string>, data: array<string, mixed>}> */
    public array $rows = [];

    /** @var list<string> */
    public array $newEntrances = [];

    public string $idealPartsSum = '0';

    public function errorCount(): int
    {
        return count(array_filter($this->rows, fn ($r) => $r['errors']));
    }

    public function canCommit(): bool
    {
        return $this->fileError === null && $this->rows !== [] && $this->errorCount() === 0;
    }
}
