<?php

namespace Tests\Unit;

use App\Domain\Banking\BankMatcher;
use App\Domain\Banking\GenericCsvParser;
use App\Support\Iban;
use Tests\TestCase;

class BankParsingTest extends TestCase
{
    public function test_iban_validation(): void
    {
        $this->assertTrue(Iban::isValid('BG80 BNBG 9661 1020 3456 78'));
        $this->assertTrue(Iban::isValid('bg18rzbb91550123456789'));
        $this->assertTrue(Iban::isValid('DE89370400440532013000'));

        $this->assertFalse(Iban::isValid('BG80BNBG96611020345679'));  // checksum
        $this->assertFalse(Iban::isValid('BG80BNBG9661102034567'));   // too short for BG
        $this->assertFalse(Iban::isValid('12345'));
        $this->assertFalse(Iban::isValid(''));
        $this->assertFalse(Iban::isValid(null));
    }

    public function test_iban_make_and_format(): void
    {
        $iban = Iban::make('BG', 'TEST915500'.'12345678');

        $this->assertTrue(Iban::isValid($iban));
        $this->assertSame(22, strlen($iban));
        $this->assertSame('BG80 BNBG 9661 1020 3456 78', Iban::format('bg80bnbg96611020345678'));
    }

    private function parse(string $csv, string $currency = 'EUR')
    {
        return (new GenericCsvParser)->parse($csv, $currency);
    }

    public function test_parses_the_documented_example(): void
    {
        $r = $this->parse((string) file_get_contents(database_path('samples/bank-statement-example.csv')));

        $this->assertNull($r->fileError);
        $this->assertSame([], $r->errors);
        $this->assertCount(3, $r->rows);
        $this->assertSame(2500, $r->rows[0]->amountMinor);
        $this->assertSame('2026-03-05', $r->rows[0]->date->toDateString());
        $this->assertSame('BG80BNBG96611020345678', $r->rows[0]->counterpartyIban);
        $this->assertSame('TX-100231', $r->rows[0]->externalId);
        $this->assertSame(-18000, $r->rows[1]->amountMinor);
        $this->assertSame(123450, $r->rows[2]->amountMinor); // "1 234,50"
        $this->assertNull($r->rows[2]->counterpartyIban);
    }

    public function test_number_and_date_formats(): void
    {
        $csv = "date,amount,reference\n2026-03-05,\"1.234,50\",a\n05/03/2026,\"1,234.50\",b\n05-03-2026,+10,c\n05.03.2026,-0.5,d\n";
        $r = $this->parse($csv);

        $this->assertSame([123450, 123450, 1000, -50], array_map(fn ($row) => $row->amountMinor, $r->rows));
        $this->assertSame(['2026-03-05', '2026-03-05', '2026-03-05', '2026-03-05'], array_map(fn ($row) => $row->date->toDateString(), $r->rows));
    }

    public function test_bad_rows_are_reported_without_aborting_the_file(): void
    {
        $csv = "date;amount;reference\n31.02.2026;10;бъдеща\n05.03.2026;abc;x\n05.03.2026;0;нула\n05.03.2026;12,345;три знака\n05.03.2026;7;добър\n";
        $r = $this->parse($csv);

        $this->assertCount(1, $r->rows);
        $this->assertSame([2, 3, 4, 5], array_column($r->errors, 'line'));
    }

    public function test_bgn_rows_are_converted_to_euro_at_the_fixed_rate(): void
    {
        $csv = "date;amount;currency;reference\n05.03.2026;195,58;BGN;x\n05.03.2026;10;EUR;y\n05.03.2026;5;USD;z\n";
        $r = $this->parse($csv, 'EUR');

        $this->assertSame([10000, 1000], array_map(fn ($row) => $row->amountMinor, $r->rows));
        $this->assertCount(1, $r->errors); // USD is not supported
    }

    public function test_file_level_problems(): void
    {
        $this->assertNotNull($this->parse("date;amount\n05.03.2026;5\n")->fileError); // no reference column
        $this->assertNotNull($this->parse("date;amount;reference\n")->fileError);      // no rows
        $this->assertNotNull($this->parse('')->fileError);
    }

    public function test_bulgarian_headers_bom_and_windows_1251(): void
    {
        $csv = "дата;сума;контрагент;основание\n05.03.2026;25,00;Иван Петров;Ап. 5\n";
        $r = $this->parse(mb_convert_encoding($csv, 'Windows-1251', 'UTF-8'));
        $this->assertSame('Иван Петров', $r->rows[0]->counterparty);

        $r = $this->parse("\xEF\xBB\xBF".$csv);
        $this->assertCount(1, $r->rows);
    }

    public function test_name_normalisation_matches_cyrillic_and_latin(): void
    {
        $this->assertSame(BankMatcher::normalizeName('Иван Петров'), BankMatcher::normalizeName('IVAN PETROV'));
        $this->assertSame('ivan petrov', BankMatcher::normalizeName('  Иван  Петров. '));
        $this->assertSame('', BankMatcher::normalizeName('123 !!!'));
    }
}
