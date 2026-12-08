<?php

namespace App\Domain\Banking;

use App\Support\Iban;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * Generic CSV statement: header row, `;` or `,` delimiter, UTF-8 (or Windows-1251), dates dd.MM.yyyy / yyyy-MM-dd,
 * decimals with `,` or `.`. Columns: date, amount, currency?, counterparty?, counterparty_iban?, reference, external_id?
 * Positive amount = incoming. Rows in BGN are converted to EUR (and back) at the fixed rate 1.95583.
 */
class GenericCsvParser implements StatementParser
{
    public const BGN_PER_EUR = StatementCurrency::BGN_PER_EUR;

    private const HEADERS = [
        'date' => ['date', 'дата', 'booked_on', 'дата на вальор'],
        'amount' => ['amount', 'сума'],
        'currency' => ['currency', 'валута'],
        'counterparty' => ['counterparty', 'контрагент', 'наредител', 'име'],
        'counterparty_iban' => ['counterparty_iban', 'iban', 'iban на контрагент'],
        'reference' => ['reference', 'основание', 'описание', 'description'],
        'external_id' => ['external_id', 'id', 'референция', 'транзакция'],
    ];

    public static function key(): string
    {
        return 'generic_csv';
    }

    public function parse(string $contents, string $accountCurrency): ParseResult
    {
        $result = new ParseResult;

        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1251'); // Excel on Windows
        }

        $contents = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $contents));
        $lines = array_values(array_filter(explode("\n", $contents), fn ($l) => trim($l, " \t;,") !== ''));

        if (count($lines) < 2) {
            $result->fileError = __('bank.errors.empty_file');

            return $result;
        }

        $delimiter = substr_count($lines[0], ';') >= substr_count($lines[0], ',') ? ';' : ',';
        $header = $this->mapHeader(str_getcsv($lines[0], $delimiter, '"', ''));

        foreach (['date', 'amount', 'reference'] as $required) {
            if (! in_array($required, $header, true)) {
                $result->fileError = __('bank.errors.missing_column', ['column' => $required]);

                return $result;
            }
        }

        foreach (array_slice($lines, 1) as $i => $line) {
            $lineNo = $i + 2;
            $cells = str_getcsv($line, $delimiter, '"', '');
            $row = [];
            foreach ($header as $index => $column) {
                if ($column !== null) {
                    $row[$column] = trim((string) ($cells[$index] ?? ''));
                }
            }

            try {
                $result->rows[] = $this->row($lineNo, $row, $accountCurrency);
            } catch (\InvalidArgumentException $e) {
                $result->errors[] = ['line' => $lineNo, 'message' => $e->getMessage()];
            }
        }

        return $result;
    }

    /** @param array<string, string> $row */
    private function row(int $line, array $row, string $accountCurrency): ParsedTransaction
    {
        $date = $this->date($row['date'] ?? '');
        $amount = $this->amount($row['amount'] ?? '');

        $currency = strtoupper($row['currency'] ?? '') ?: $accountCurrency;
        $amount = StatementCurrency::toAccount($amount, $currency, $accountCurrency);

        if ($amount === 0) {
            throw new \InvalidArgumentException(__('bank.errors.zero_amount'));
        }

        $iban = ($row['counterparty_iban'] ?? '') !== '' ? Iban::normalize($row['counterparty_iban']) : null;
        $reference = $row['reference'] ?? '';

        return new ParsedTransaction(
            $line, $date, $amount,
            ($row['counterparty'] ?? '') !== '' ? $row['counterparty'] : null,
            $iban,
            $reference,
            ($row['external_id'] ?? '') !== '' ? $row['external_id'] : null,
        );
    }

    private function date(string $value): CarbonImmutable
    {
        foreach (['d.m.Y', 'Y-m-d', 'd/m/Y', 'd-m-Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value);
            } catch (InvalidFormatException) {
                continue; // Carbon 3 throws instead of returning false: try the next format
            }

            // Reject impossible dates such as 31.02.2026 that PHP would roll over to March.
            if ($date->format($format) === $value) {
                return $date;
            }
        }

        throw new \InvalidArgumentException(__('bank.errors.bad_date', ['value' => $value]));
    }

    /** "1 234,50", "1.234,50", "-180,00", "25.5" -> minor units. */
    private function amount(string $value): int
    {
        $v = str_replace([' ', "\u{00A0}"], '', $value);

        if (str_contains($v, ',') && str_contains($v, '.')) {
            // The separator that appears last is the decimal one; the other is a thousands separator.
            $v = strrpos($v, ',') > strrpos($v, '.') ? str_replace('.', '', $v) : str_replace(',', '', $v);
        }
        $v = str_replace(',', '.', $v);

        if (! preg_match('/^[+-]?\d{1,12}(\.\d{1,2})?$/', $v)) {
            throw new \InvalidArgumentException(__('bank.errors.bad_amount', ['value' => $value]));
        }

        return Money::parse(ltrim($v, '+'));
    }

    /** @return list<string|null> */
    private function mapHeader(array $cells): array
    {
        $lookup = [];
        foreach (self::HEADERS as $column => $aliases) {
            foreach ($aliases as $alias) {
                $lookup[$alias] = $column;
            }
        }

        return array_map(fn ($c) => $lookup[mb_strtolower(trim((string) $c))] ?? null, $cells);
    }
}
