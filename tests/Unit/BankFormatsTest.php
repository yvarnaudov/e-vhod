<?php

namespace Tests\Unit;

use App\Domain\Banking\Camt053Parser;
use App\Domain\Banking\Mt940Parser;
use App\Domain\Banking\ParserRegistry;
use Tests\TestCase;

class BankFormatsTest extends TestCase
{
    private function sample(string $file): string
    {
        return (string) file_get_contents(database_path('samples/'.$file));
    }

    public function test_the_registry_offers_all_formats(): void
    {
        $this->assertSame(['generic_csv', 'mt940', 'camt053'], array_keys(ParserRegistry::options()));
        $this->assertInstanceOf(Mt940Parser::class, ParserRegistry::make('mt940'));
        $this->assertInstanceOf(Camt053Parser::class, ParserRegistry::make('camt053'));
    }

    // ---- MT940 --------------------------------------------------------------------------------------------------

    public function test_mt940_example_file(): void
    {
        $r = (new Mt940Parser)->parse($this->sample('bank-statement-example.mt940'), 'EUR');

        $this->assertNull($r->fileError);
        $this->assertSame([], $r->errors);
        $this->assertCount(2, $r->rows);

        [$in, $out] = $r->rows;
        $this->assertSame('2026-03-05', $in->date->toDateString());
        $this->assertSame(2500, $in->amountMinor);
        $this->assertSame('Иван Петров', $in->counterparty);
        $this->assertSame('BG18RZBB91550123456789', $in->counterpartyIban);
        $this->assertSame('Ап. 12 вх. А такса 2026-03', $in->reference);
        $this->assertSame('TX-100231', $in->externalId);

        $this->assertSame(-18000, $out->amountMinor);
        $this->assertSame('Асансьори ЕООД', $out->counterparty);
        $this->assertSame('BG18RZBB91550123456789', $out->counterpartyIban);
        $this->assertSame('Поддръжка асансьор 02/2026', $out->reference);
        $this->assertSame('TX-100245', $out->externalId);
    }

    public function test_mt940_free_text_reversals_amounts_and_entry_dates(): void
    {
        $file = implode("\r\n", [
            ':20:X', ':25:BG80BNBG96611020345678', ':60F:C251230EUR0,00',
            ':61:2512310102C10,5NTRFNONREF',                       // entry date after the year end: 2026-01-02; "10,5" = 10.50
            ':86:Плащане вход Б BG18 RZBB 9155 0123 4567 89 благодаря',
            ':61:260110D7,NTRFREF-1//BANK-9',                      // "7," = 7.00
            ':86:?20Връщане',
            ':61:260111RC3,25NTRFNONREF',                          // reversal of a credit = outgoing
            ':86:',
            ':61:260112RD1,00NTRFNONREF',                          // reversal of a debit = incoming
            ':62F:C260112EUR0,00', '',
        ]);
        $r = (new Mt940Parser)->parse($file, 'EUR');

        $this->assertCount(4, $r->rows);
        $this->assertSame('2026-01-02', $r->rows[0]->date->toDateString());
        $this->assertSame(1050, $r->rows[0]->amountMinor);
        $this->assertSame('BG18RZBB91550123456789', $r->rows[0]->counterpartyIban, 'an IBAN written in groups is found');
        $this->assertSame('Плащане вход Б BG18 RZBB 9155 0123 4567 89 благодаря', $r->rows[0]->reference);
        $this->assertNull($r->rows[0]->externalId);
        $this->assertSame(-700, $r->rows[1]->amountMinor);
        $this->assertSame('BANK-9', $r->rows[1]->externalId);
        $this->assertSame(-325, $r->rows[2]->amountMinor);
        $this->assertSame('', $r->rows[2]->reference);
        $this->assertSame(100, $r->rows[3]->amountMinor);
    }

    public function test_mt940_converts_the_fixed_bgn_rate_and_rejects_other_currencies(): void
    {
        $bgn = ":20:X\n:60F:C260101BGN0,00\n:61:260105C195,58NTRFNONREF\n:86:?20x\n:62F:C260105BGN195,58\n";
        $this->assertSame(10000, (new Mt940Parser)->parse($bgn, 'EUR')->rows[0]->amountMinor);

        $usd = str_replace('BGN', 'USD', $bgn);
        $r = (new Mt940Parser)->parse($usd, 'EUR');
        $this->assertCount(0, $r->rows);
        $this->assertCount(1, $r->errors);
    }

    public function test_mt940_reports_bad_lines_without_dropping_the_rest(): void
    {
        $file = ":20:X\n:60F:C260101EUR0,00\n:61:nonsense\n:86:x\n:61:260105C5,00NTRFNONREF\n:86:?20ok\n";
        $r = (new Mt940Parser)->parse($file, 'EUR');

        $this->assertCount(1, $r->rows);
        $this->assertSame([3], array_column($r->errors, 'line'));
        $this->assertSame('ok', $r->rows[0]->reference);
    }

    public function test_mt940_needs_transactions_and_reads_windows_1251(): void
    {
        $this->assertNotNull((new Mt940Parser)->parse("hello\nworld", 'EUR')->fileError);
        $this->assertNotNull((new Mt940Parser)->parse('', 'EUR')->fileError);

        $cp1251 = mb_convert_encoding(":20:X\n:60F:C260101EUR0,00\n:61:260105C5,00NTRFNONREF\n:86:?20Такса?32Иван\n", 'Windows-1251', 'UTF-8');
        $r = (new Mt940Parser)->parse($cp1251, 'EUR');
        $this->assertSame('Такса', $r->rows[0]->reference);
        $this->assertSame('Иван', $r->rows[0]->counterparty);
    }

    // ---- camt.053 -----------------------------------------------------------------------------------------------

    public function test_camt053_example_file(): void
    {
        $r = (new Camt053Parser)->parse($this->sample('bank-statement-example.camt053.xml'), 'EUR');

        $this->assertNull($r->fileError);
        $this->assertSame([], $r->errors);
        $this->assertCount(2, $r->rows);

        [$in, $out] = $r->rows;
        $this->assertSame('2026-03-05', $in->date->toDateString());
        $this->assertSame(2500, $in->amountMinor);
        $this->assertSame('Иван Петров', $in->counterparty);
        $this->assertSame('BG18RZBB91550123456789', $in->counterpartyIban);
        $this->assertSame('Ап. 12 вх. А такса 2026-03', $in->reference);
        $this->assertSame('TX-100231', $in->externalId);

        $this->assertSame(-18000, $out->amountMinor);
        $this->assertSame('Асансьори ЕООД', $out->counterparty, 'the creditor of a debit');
        $this->assertSame('Поддръжка асансьор 02/2026', $out->reference);
    }

    private function camt(string $entries): string
    {
        return '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt><Stmt>'.$entries.'</Stmt></BkToCstmrStmt></Document>';
    }

    public function test_camt053_reversals_batches_and_currencies(): void
    {
        $xml = $this->camt('
            <Ntry><Amt Ccy="EUR">10.00</Amt><CdtDrtInd>CRDT</CdtDrtInd><RvslInd>true</RvslInd><BookgDt><DtTm>2026-04-01T10:00:00</DtTm></BookgDt><AddtlNtryInf>Сторно</AddtlNtryInf></Ntry>
            <Ntry><Amt Ccy="EUR">30.00</Amt><CdtDrtInd>CRDT</CdtDrtInd><AcctSvcrRef>B1</AcctSvcrRef><BookgDt><Dt>2026-04-02</Dt></BookgDt><NtryDtls>
                <TxDtls><Refs><AcctSvcrRef>D1</AcctSvcrRef></Refs><AmtDtls><TxAmt><Amt Ccy="EUR">10.00</Amt></TxAmt></AmtDtls><RltdPties><Dbtr><Pty><Nm>Първи</Nm></Pty></Dbtr></RltdPties><RmtInf><Ustrd>ап. 1</Ustrd></RmtInf></TxDtls>
                <TxDtls><AmtDtls><TxAmt><Amt Ccy="EUR">20.00</Amt></TxAmt></AmtDtls><RmtInf><Ustrd>ап. 2</Ustrd><Ustrd>вх. Б</Ustrd></RmtInf></TxDtls>
            </NtryDtls></Ntry>
            <Ntry><Amt Ccy="BGN">195.58</Amt><CdtDrtInd>CRDT</CdtDrtInd><BookgDt><Dt>2026-04-03</Dt></BookgDt></Ntry>');
        $r = (new Camt053Parser)->parse($xml, 'EUR');

        $this->assertSame([], $r->errors);
        $this->assertCount(4, $r->rows);
        $this->assertSame(-1000, $r->rows[0]->amountMinor, 'a reversed credit goes out');
        $this->assertSame('2026-04-01', $r->rows[0]->date->toDateString());
        $this->assertSame('Сторно', $r->rows[0]->reference);

        $this->assertSame([1000, 2000], [$r->rows[1]->amountMinor, $r->rows[2]->amountMinor]);
        $this->assertSame('Първи', $r->rows[1]->counterparty, 'the 2019+ Pty/Nm layout');
        $this->assertSame('ап. 2 вх. Б', $r->rows[2]->reference);
        $this->assertSame(['D1', 'B1#1'], [$r->rows[1]->externalId, $r->rows[2]->externalId], 'each detail gets its own id so none is dropped as a duplicate');

        $this->assertSame(10000, $r->rows[3]->amountMinor, 'BGN converted at the fixed rate');
    }

    public function test_camt053_reports_bad_entries_and_bad_files(): void
    {
        $r = (new Camt053Parser)->parse($this->camt('
            <Ntry><Amt Ccy="EUR">1.00</Amt><BookgDt><Dt>2026-04-01</Dt></BookgDt></Ntry>
            <Ntry><Amt Ccy="EUR">abc</Amt><CdtDrtInd>CRDT</CdtDrtInd><BookgDt><Dt>2026-04-01</Dt></BookgDt></Ntry>
            <Ntry><Amt Ccy="EUR">1.00</Amt><CdtDrtInd>CRDT</CdtDrtInd><BookgDt><Dt>soon</Dt></BookgDt></Ntry>
            <Ntry><Amt Ccy="USD">1.00</Amt><CdtDrtInd>CRDT</CdtDrtInd><BookgDt><Dt>2026-04-01</Dt></BookgDt></Ntry>
            <Ntry><Amt Ccy="EUR">5.00</Amt><CdtDrtInd>CRDT</CdtDrtInd><BookgDt><Dt>2026-04-01</Dt></BookgDt></Ntry>'), 'EUR');

        $this->assertCount(1, $r->rows);
        $this->assertSame([1, 2, 3, 4], array_column($r->errors, 'line'));

        $this->assertNotNull((new Camt053Parser)->parse('not xml at all', 'EUR')->fileError);
        $this->assertNotNull((new Camt053Parser)->parse($this->camt(''), 'EUR')->fileError);
    }

    public function test_camt053_refuses_documents_with_a_doctype(): void
    {
        $xxe = '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file:///etc/passwd">]><Document><Ntry><Amt Ccy="EUR">1.00</Amt><CdtDrtInd>CRDT</CdtDrtInd><AddtlNtryInf>&x;</AddtlNtryInf></Ntry></Document>';
        $r = (new Camt053Parser)->parse($xxe, 'EUR');

        $this->assertNotNull($r->fileError);
        $this->assertCount(0, $r->rows);
    }
}
