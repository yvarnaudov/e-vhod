<?php

namespace App\Domain\Banking;

use App\Support\Iban;
use Carbon\CarbonImmutable;

/**
 * SWIFT MT940 customer statement (the plain text format most banks export as .sta/.mt940/.txt).
 *
 * One transaction = a `:61:` line plus its `:86:` information. Sign comes from the debit/credit mark (D/RC are outgoing,
 * C/RD incoming); the currency from the opening balance (`:60F:`/`:60M:`) and is converted at the fixed BGN/EUR rate when it
 * differs from the account's. In `:86:` the structured `?NN` sub-fields (?20–?29 purpose, ?32/?33 name, ?31 account) and
 * the `/NAME/…/REMI/…` style are understood; anything else is taken as the purpose, and an IBAN found in the text is the
 * counterparty's. Several statements in one file are fine.
 */
class Mt940Parser implements StatementParser
{
    public static function key(): string
    {
        return 'mt940';
    }

    public function parse(string $contents, string $accountCurrency): ParseResult
    {
        $result = new ParseResult;

        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1251');
        }
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', str_replace(["\r\n", "\r"], "\n", $contents));

        $tags = $this->tags($contents);
        if (! collect($tags)->contains(fn ($t) => $t['tag'] === '61')) {
            $result->fileError = __('bank.errors.mt940_empty');

            return $result;
        }

        $currency = $accountCurrency;
        $pending = null;

        foreach ($tags as $t) {
            if (in_array($t['tag'], ['60F', '60M'], true)) {
                $currency = preg_match('/^[CD]\d{6}([A-Z]{3})/', $t['value'], $m) ? $m[1] : $accountCurrency;
            } elseif ($t['tag'] === '61') {
                $this->flush($pending, $result, $accountCurrency);
                $pending = ['line' => $t['line'], 'value' => $t['value'], 'currency' => $currency, 'info' => ''];
            } elseif ($t['tag'] === '86' && $pending !== null && $pending['info'] === '') {
                $pending['info'] = $t['value'];
            } elseif (in_array($t['tag'], ['62F', '62M', '20'], true)) {
                $this->flush($pending, $result, $accountCurrency);
                $pending = null;
            }
        }
        $this->flush($pending, $result, $accountCurrency);

        return $result;
    }

    /** @return list<array{tag: string, value: string, line: int}> a tag's value runs until the next `:NN:` line */
    private function tags(string $contents): array
    {
        $tags = [];
        $current = null;

        foreach (explode("\n", $contents) as $i => $line) {
            if (preg_match('/^:(\d{2}[A-Z]?):(.*)$/', $line, $m)) {
                if ($current) {
                    $tags[] = $current;
                }
                $current = ['tag' => $m[1], 'value' => $m[2], 'line' => $i + 1];
            } elseif ($current && ! str_starts_with($line, '-') && trim($line) !== '') {
                $current['value'] .= "\n".$line;
            }
        }
        if ($current) {
            $tags[] = $current;
        }

        return $tags;
    }

    /** @param array{line: int, value: string, currency: string, info: string}|null $p */
    private function flush(?array $p, ParseResult $result, string $accountCurrency): void
    {
        if ($p === null) {
            return;
        }

        try {
            $result->rows[] = $this->transaction($p, $accountCurrency);
        } catch (\InvalidArgumentException $e) {
            $result->errors[] = ['line' => $p['line'], 'message' => $e->getMessage()];
        }
    }

    /** @param array{line: int, value: string, currency: string, info: string} $p */
    private function transaction(array $p, string $accountCurrency): ParsedTransaction
    {
        $first = explode("\n", $p['value'], 2);

        // YYMMDD [MMDD] (D|C|RD|RC) [funds code] amount N<type> reference [//bank reference]
        if (! preg_match('/^(\d{6})(\d{4})?(RC|RD|C|D)[A-Z]?(\d+(?:,\d*)?)N[A-Z0-9]{3}([^\/]*)(?:\/\/(.*))?$/', $first[0], $m)) {
            throw new \InvalidArgumentException(__('bank.errors.mt940_line', ['value' => mb_substr($first[0], 0, 60)]));
        }

        $value = CarbonImmutable::createFromFormat('!ymd', $m[1]);
        $date = $m[2] !== '' ? $this->bookingDate($value, $m[2]) : $value;

        $minor = $this->minor($m[4]);
        $sign = in_array($m[3], ['C', 'RD'], true) ? 1 : -1;
        $amount = StatementCurrency::toAccount($sign * $minor, $p['currency'], $accountCurrency);
        if ($amount === 0) {
            throw new \InvalidArgumentException(__('bank.errors.zero_amount'));
        }

        [$name, $iban, $purpose] = $this->information($p['info']);
        $customerRef = trim($m[5]);
        $bankRef = trim($m[6] ?? '');
        $reference = $purpose !== '' ? $purpose : (in_array($customerRef, ['', 'NONREF'], true) ? '' : $customerRef);

        return new ParsedTransaction($p['line'], $date, $amount, $name, $iban, $reference, $bankRef !== '' ? $bankRef : null);
    }

    /** The entry date is MMDD in the value date's year, or the neighbouring year around New Year. */
    private function bookingDate(CarbonImmutable $value, string $mmdd): CarbonImmutable
    {
        $entry = CarbonImmutable::createFromFormat('!Ymd', $value->format('Y').$mmdd);

        return match (true) {
            $entry->diffInDays($value, false) > 180 => $entry->addYear(),
            $entry->diffInDays($value, false) < -180 => $entry->subYear(),
            default => $entry,
        };
    }

    /** "1234,56" / "25," / "100" → minor units. */
    private function minor(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode(',', $amount, 2), 2, '');

        if (strlen($fraction) > 2) {
            throw new \InvalidArgumentException(__('bank.errors.bad_amount', ['value' => $amount]));
        }

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    /** @return array{0: ?string, 1: ?string, 2: string} name, counterparty IBAN, purpose */
    private function information(string $info): array
    {
        $info = trim($info);
        if ($info === '') {
            return [null, null, ''];
        }

        $name = $iban = null;
        $purpose = '';

        if (preg_match_all('/\?(\d{2})([^?]*)/', str_replace("\n", '', $info), $fields, PREG_SET_ORDER)) {
            $sub = [];
            foreach ($fields as [, $n, $text]) {
                $sub[(int) $n] = ($sub[(int) $n] ?? '').trim($text);
            }
            $purpose = trim(implode(' ', array_filter(array_intersect_key($sub, array_flip(range(20, 29))))));
            $name = trim(($sub[32] ?? '').' '.($sub[33] ?? '')) ?: null;
            $iban = $this->iban($sub[31] ?? '') ?? $this->iban($info);
        } elseif (str_contains($info, '/NAME/') || str_contains($info, '/REMI/') || str_contains($info, '/IBAN/')) {
            $flat = str_replace("\n", '', $info);
            $name = preg_match('#/NAME/(.*?)(?=/[A-Z]{3,4}/|$)#', $flat, $m) ? trim($m[1]) : null;
            $purpose = preg_match('#/REMI/(.*?)(?=/[A-Z]{3,4}/|$)#', $flat, $m) ? trim($m[1]) : '';
            $iban = $this->iban(preg_match('#/IBAN/([A-Z0-9 ]+)#', $flat, $m) ? $m[1] : $info);
        } else {
            $purpose = trim(preg_replace('/\s+/', ' ', $info));
            $iban = $this->iban($info);
        }

        return [$name ?: null, $iban, $purpose];
    }

    /** The first valid IBAN in a piece of text (also when written in groups of four). */
    private function iban(string $text): ?string
    {
        $text = strtoupper($text);

        if (preg_match_all('/\b[A-Z]{2}\d{2}(?=[ A-Z0-9])/', $text, $starts, PREG_OFFSET_CAPTURE)) {
            foreach ($starts[0] as [, $offset]) {
                $tail = str_replace(' ', '', substr($text, $offset, 48));

                for ($length = min(34, strlen($tail)); $length >= 15; $length--) {
                    if (Iban::isValid(substr($tail, 0, $length))) {
                        return Iban::normalize(substr($tail, 0, $length));
                    }
                }
            }
        }

        return null;
    }
}
