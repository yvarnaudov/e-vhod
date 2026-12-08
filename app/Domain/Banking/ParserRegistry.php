<?php

namespace App\Domain\Banking;

use InvalidArgumentException;

class ParserRegistry
{
    /** @var array<string, class-string<StatementParser>> */
    private const PARSERS = [GenericCsvParser::class, Mt940Parser::class, Camt053Parser::class];

    /** @return array<string, string> key => label */
    public static function options(): array
    {
        $options = [];
        foreach (self::PARSERS as $class) {
            $options[$class::key()] = __('bank.parsers.'.$class::key());
        }

        return $options;
    }

    public static function make(string $key): StatementParser
    {
        foreach (self::PARSERS as $class) {
            if ($class::key() === $key) {
                return new $class;
            }
        }

        throw new InvalidArgumentException("Unknown statement parser [{$key}].");
    }
}
