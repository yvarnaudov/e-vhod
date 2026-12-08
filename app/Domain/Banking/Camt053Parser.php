<?php

namespace App\Domain\Banking;

use App\Support\Iban;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * ISO 20022 camt.053 (bank-to-customer statement, XML). Works across versions by matching on element names only.
 *
 * One `Ntry` = one transaction; an entry that carries several `TxDtls` with their own amounts (a batch) becomes one
 * transaction per detail. `CdtDrtInd` gives the direction (flipped by `RvslInd`), the booking date is `BookgDt`, the
 * counterparty is the debtor of a credit and the creditor of a debit, and the purpose is `RmtInf/Ustrd`.
 * Documents with a DOCTYPE are refused (no external entities, ever).
 */
class Camt053Parser implements StatementParser
{
    public static function key(): string
    {
        return 'camt053';
    }

    public function parse(string $contents, string $accountCurrency): ParseResult
    {
        $result = new ParseResult;

        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $contents)) {
            $result->fileError = __('bank.errors.xml_doctype');

            return $result;
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($contents, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            $result->fileError = __('bank.errors.xml_invalid');

            return $result;
        }

        $xpath = new DOMXPath($dom);
        $entries = $xpath->query("//*[local-name()='Ntry']");

        if ($entries->length === 0) {
            $result->fileError = __('bank.errors.camt_empty');

            return $result;
        }

        foreach ($entries as $index => $entry) {
            try {
                foreach ($this->entry($xpath, $entry, $index + 1, $accountCurrency) as $row) {
                    $result->rows[] = $row;
                }
            } catch (\InvalidArgumentException $e) {
                $result->errors[] = ['line' => $index + 1, 'message' => $e->getMessage()];
            }
        }

        return $result;
    }

    /** @return list<ParsedTransaction> */
    private function entry(DOMXPath $x, DOMElement $entry, int $line, string $accountCurrency): array
    {
        $text = fn (string $path, ?DOMElement $ctx = null) => ($n = $x->query($path, $ctx ?? $entry)->item(0)) ? trim($n->textContent) : null;

        $credit = match ($text("*[local-name()='CdtDrtInd']")) {
            'CRDT' => true,
            'DBIT' => false,
            default => throw new \InvalidArgumentException(__('bank.errors.camt_direction')),
        };
        if (strtolower((string) $text("*[local-name()='RvslInd']")) === 'true') {
            $credit = ! $credit;
        }

        $date = $this->date($text("*[local-name()='BookgDt']/*") ?? $text("*[local-name()='ValDt']/*"));
        $entryRef = $text("*[local-name()='AcctSvcrRef']") ?? $text("*[local-name()='NtryRef']");

        $details = $x->query("*[local-name()='NtryDtls']/*[local-name()='TxDtls']", $entry);
        $parts = [];

        // A batch: every detail with its own amount is a transaction of its own.
        $own = [];
        foreach ($details as $d) {
            $amount = $x->query(".//*[local-name()='TxAmt']/*[local-name()='Amt']", $d)->item(0);
            if ($amount) {
                $own[] = [$d, $amount];
            }
        }

        if (count($own) > 1) {
            foreach ($own as [$d, $amount]) {
                $parts[] = [$d, $amount];
            }
        } else {
            $parts[] = [$details->item(0), $x->query("*[local-name()='Amt']", $entry)->item(0)];
        }

        $rows = [];
        foreach ($parts as [$detail, $amountNode]) {
            if (! $amountNode) {
                throw new \InvalidArgumentException(__('bank.errors.bad_amount', ['value' => '']));
            }

            $minor = $this->minor(trim($amountNode->textContent));
            $amount = StatementCurrency::toAccount(($credit ? 1 : -1) * $minor, strtoupper($amountNode->getAttribute('Ccy')) ?: $accountCurrency, $accountCurrency);
            if ($amount === 0) {
                throw new \InvalidArgumentException(__('bank.errors.zero_amount'));
            }

            $partyTag = $credit ? 'Dbtr' : 'Cdtr';
            $name = $detail ? ($text(".//*[local-name()='{$partyTag}']//*[local-name()='Nm']", $detail) ?? $text(".//*[local-name()='RltdPties']//*[local-name()='Nm']", $detail)) : null;
            $iban = $detail ? $text(".//*[local-name()='{$partyTag}Acct']//*[local-name()='IBAN']", $detail) : null;

            $purpose = '';
            if ($detail) {
                $lines = [];
                foreach ($x->query(".//*[local-name()='RmtInf']/*[local-name()='Ustrd']", $detail) as $u) {
                    $lines[] = trim($u->textContent);
                }
                $purpose = trim(implode(' ', $lines));
                $purpose = $purpose !== '' ? $purpose : (string) ($text(".//*[local-name()='AddtlTxInf']", $detail) ?? '');
            }
            $purpose = $purpose !== '' ? $purpose : (string) ($text("*[local-name()='AddtlNtryInf']") ?? '');

            $detailRef = $detail ? $text(".//*[local-name()='Refs']/*[local-name()='AcctSvcrRef']", $detail) : null;
            $external = count($parts) > 1 ? ($detailRef ?? ($entryRef ? $entryRef.'#'.count($rows) : null)) : ($detailRef ?? $entryRef);

            $rows[] = new ParsedTransaction($line, $date, $amount, $name ?: null, $iban ? Iban::normalize($iban) : null, $purpose, $external);
        }

        return $rows;
    }

    private function date(?string $value): CarbonImmutable
    {
        if ($value && preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $m)) {
            try {
                return CarbonImmutable::createFromFormat('!Y-m-d', $m[1]);
            } catch (\Throwable) {
            }
        }

        throw new \InvalidArgumentException(__('bank.errors.bad_date', ['value' => (string) $value]));
    }

    /** "25.00" (always a dot, at most 2 decimals for EUR/BGN) → minor units. */
    private function minor(string $amount): int
    {
        if (! preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/', $amount, $m)) {
            throw new \InvalidArgumentException(__('bank.errors.bad_amount', ['value' => $amount]));
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }
}
