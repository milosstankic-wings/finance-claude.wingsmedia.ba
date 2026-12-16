<?php

namespace Tests\Unit\Banking;

use App\Domain\Banking\Parsers\NlbPdfV1;
use App\Domain\Banking\Parsers\NlbSarajevoPdfV1;
use App\Domain\Banking\Parsers\ParserRegistry;
use PHPUnit\Framework\TestCase;

class NlbSarajevoPdfV1Test extends TestCase
{
    private function text(): string
    {
        return file_get_contents(__DIR__.'/../../Fixtures/banking/nlb_sarajevo_v1.txt');
    }

    public function test_cita_zaglavlje_stanja_i_stavke(): void
    {
        $text = $this->text();
        $this->assertFalse((new NlbPdfV1())->supports($text, []));
        $parser = ParserRegistry::default()->find($text);
        $this->assertInstanceOf(NlbSarajevoPdfV1::class, $parser);

        $d = $parser->parse($text, ['filename' => '1321000000000011_260112_007_BAM.pdf']);
        $this->assertSame(['7', '2026-01-12', '1321000000000011', 'BAM'], [$d->statementNumber, $d->statementDate, $d->accountNumber, $d->currency]);
        $this->assertSame(['1000.0000', '2334.2500', '100.2500', '1434.5000'], [$d->openingBalance, $d->closingBalance, $d->totalDebit, $d->totalCredit]);
        $this->assertCount(3, $d->lines);
        $this->assertSame([], $d->warnings);
        [$card, $buyer, $supplier] = $d->lines;
        $this->assertSame(['1234.5000', '0.0000', 'Poravnanje po MC/Maestro karticama'], [$card->credit, $card->debit, $card->description]);
        $this->assertSame(['KUPAC ČETIRI D.O.O. UL. PRVA 1 BRČKO', '1610000000000002', '1322634870000002', 'Uplata po računu 26-3000-000999'],
            [$buyer->counterpartyName, $buyer->counterpartyAccount, $buyer->bankReference, $buyer->description]);
        $this->assertSame('100.2500', $supplier->debit);
    }

    public function test_naziv_iznad_reda_s_iznosima_pripada_toj_stavci(): void
    {
        $table = <<<'T'
     Rbr. Broj naloga       dužnika/primatelja            Svrha doznake                                  Duguje       Potražuje
                            NLB BANKA DD                  Poravnanje po karticama
      1   1327310000000001                                                                                   0.00         114.66
          1322634870000001
                            KUPAC D.O.O.                  Uplata računa
      2   1610000000000002                                                                                   0.00          10.00
          1322634870000002
T;
        $text = preg_replace('/^Rbr\..*?(?=^\s+Ukupan promet)/msu', $table."\n", $this->text());
        $d = (new NlbSarajevoPdfV1())->parse($text, []);

        $this->assertSame([['NLB BANKA DD', 'Poravnanje po karticama', '1322634870000001'], ['KUPAC D.O.O.', 'Uplata računa', '1322634870000002']],
            array_map(fn ($l) => [$l->counterpartyName, $l->description, $l->bankReference], $d->lines));
        $this->assertNull($d->currency, 'valuta se ne pogađa kad je nema u nazivu fajla');
    }
}
