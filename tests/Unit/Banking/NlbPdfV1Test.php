<?php

namespace Tests\Unit\Banking;

use App\Domain\Banking\Parsers\NlbPdfV1;
use App\Domain\Banking\Parsers\ParserRegistry;
use PHPUnit\Framework\TestCase;

class NlbPdfV1Test extends TestCase
{
    private function fixture(): string
    {
        return file_get_contents(__DIR__.'/../../Fixtures/banking/nlb_usd_v1.txt');
    }

    public function test_registar_prepoznaje_nlb_izvod(): void
    {
        $parser = ParserRegistry::default()->find($this->fixture(), ['filename' => 'izvod.pdf']);

        $this->assertInstanceOf(NlbPdfV1::class, $parser);
    }

    public function test_zaglavlje_i_stanja_se_citaju(): void
    {
        $draft = (new NlbPdfV1())->parse($this->fixture(), []);

        $this->assertSame('nlb', $draft->bankCode);
        $this->assertSame('13', $draft->statementNumber);
        $this->assertSame('2026-05-14', $draft->statementDate);
        $this->assertSame('99900001', $draft->accountNumber);
        $this->assertSame('BA395620999900000001', $draft->normalizedIban());
        $this->assertSame('USD', $draft->currency);
        $this->assertSame(2026, $draft->fiscalYear());
        $this->assertSame('1250.0000', $draft->openingBalance);
        $this->assertSame('1737.5000', $draft->closingBalance);
        $this->assertSame('12.5000', $draft->totalDebit);
        $this->assertSame('500.0000', $draft->totalCredit);
        $this->assertSame('2135.0000', $draft->meta['opening_balance_bam']);
        $this->assertSame('2967.6500', $draft->meta['closing_balance_bam']);
        $this->assertSame([], $draft->warnings);
    }

    public function test_stavke_nose_valutu_racuna_a_km_protivvrijednost_u_raw(): void
    {
        $draft = (new NlbPdfV1())->parse($this->fixture(), []);

        $this->assertCount(2, $draft->lines);
        [$priliv, $trosak] = $draft->lines;

        $this->assertSame('2026-05-14', $priliv->bookingDate);
        $this->assertSame('2026-05-13', $priliv->valueDate);
        $this->assertSame('700000111', $priliv->bankReference);
        $this->assertSame('Priliv po fakturi 26-3000-000777 TEST KUPAC 700000112', $priliv->description);
        $this->assertSame('0.0000', $priliv->debit);
        $this->assertSame('500.0000', $priliv->credit);
        $this->assertSame('854.0000', $priliv->raw['credit_bam']);
        $this->assertSame('0.0000', $priliv->raw['debit_bam']);
        $this->assertSame('240000001/26', $priliv->raw['document_number']);

        $this->assertSame('12.5000', $trosak->debit);
        $this->assertSame('0.0000', $trosak->credit);
        $this->assertSame('21.3500', $trosak->raw['debit_bam']);
        $this->assertSame('Naplata troškova ino banke po nalogu', $trosak->description);
    }

    public function test_hash_sadrzaja_se_mijenja_kad_se_promijeni_iznos(): void
    {
        $a = (new NlbPdfV1())->parse($this->fixture(), []);
        $b = (new NlbPdfV1())->parse(str_replace('500,00', '501,00', $this->fixture()), []);

        $this->assertNotSame($a->contentHash(), $b->contentHash());
        $this->assertSame($a->contentHash(), (new NlbPdfV1())->parse($this->fixture(), [])->contentHash());
    }

    public function test_bez_zaglavlja_tabele_baca_gresku_a_ne_prazan_izvod(): void
    {
        $this->expectException(\App\Domain\Banking\Parsers\ParseException::class);

        (new NlbPdfV1())->parse("NLB Banka a.d.\nIZVOD broj: 5\nDatum: 01.02.2026\nValuta: USD\nPrethodno stanje\n", []);
    }
}
