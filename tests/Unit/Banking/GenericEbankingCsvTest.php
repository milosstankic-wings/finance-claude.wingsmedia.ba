<?php

namespace Tests\Unit\Banking;

use App\Domain\Banking\Parsers\GenericEbankingCsv;
use App\Domain\Banking\Parsers\ParserRegistry;
use PHPUnit\Framework\TestCase;

class GenericEbankingCsvTest extends TestCase
{
    private function fixture(): string
    {
        return file_get_contents(__DIR__.'/../../Fixtures/banking/ebanking_export_v1.csv');
    }

    public function test_registar_prepoznaje_csv_izvoz(): void
    {
        $this->assertInstanceOf(GenericEbankingCsv::class, ParserRegistry::default()->find($this->fixture(), ['filename' => '73.csv']));
    }

    public function test_redovi_se_citaju_sa_smjerom_i_partnerom(): void
    {
        $draft = (new GenericEbankingCsv())->parse($this->fixture(), ['currency' => 'BAM']);

        $this->assertSame('999000000001', $draft->accountNumber);
        $this->assertSame('2026-04-10', $draft->periodFrom);
        $this->assertSame('2026-04-10', $draft->statementDate);
        $this->assertSame('CSV-2026-04-10_2026-04-10', $draft->statementNumber);
        $this->assertSame('BAM', $draft->currency);
        $this->assertNull($draft->openingBalance);
        $this->assertCount(3, $draft->lines);

        $this->assertSame('405.5400', $draft->lines[0]->credit);
        $this->assertSame('0.0000', $draft->lines[0]->debit);
        $this->assertSame('DEMO APOTEKA JEDAN TUZLA', $draft->lines[0]->counterpartyName);
        $this->assertSame('1320000000000001', $draft->lines[0]->counterpartyAccount);
        $this->assertSame('UPLATA PO RN 26 3000 000125', $draft->lines[0]->description);

        $this->assertSame('DEMO APOTEKA DVA, LIVNO', $draft->lines[1]->counterpartyName);

        $this->assertSame('5029.2300', $draft->lines[2]->debit);
        $this->assertSame('ASA Banka d.d. Sarajevo', $draft->lines[2]->counterpartyName);
        $this->assertSame('3237.5400', $draft->totalCredit);
        $this->assertSame('5029.2300', $draft->totalDebit);
        $this->assertNotEmpty($draft->warnings, 'CSV bez stanja mora nositi upozorenje');
    }
}
