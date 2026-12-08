<?php

namespace App\Domain\Banking;

/** One implementation per bank statement format. Register new ones in ParserRegistry. */
interface StatementParser
{
    public static function key(): string;

    /** @param string $accountCurrency currency of the bank account the statement belongs to */
    public function parse(string $contents, string $accountCurrency): ParseResult;
}
