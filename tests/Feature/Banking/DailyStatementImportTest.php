<?php

namespace Tests\Feature\Banking;

use App\Domain\Audit\Audit;
use App\Domain\Banking\CreditPosition;
use App\Domain\Banking\FxConverter;
use App\Domain\Banking\Parsers\ParserRegistry;
use App\Domain\Banking\Pdf\PdfText;
use App\Domain\Banking\Pdf\PopplerTextExtractor;
use App\Domain\Banking\Pdf\SimplePdfTextExtractor;
use App\Domain\Banking\Pdf\SmalotTextExtractor;
use App\Domain\Banking\StatementControls;
use App\Domain\Banking\StatementImportService;
use App\Domain\Banking\TransactionClassifier;
use App\Domain\Banking\TransferMatcher;
use App\Models\Statement;
use App\Models\Transaction;

class DailyStatementImportTest extends BankingTestCase
{
    private function stageFixture(string $fixture)
    {
        $text = file_get_contents(base_path('tests/Fixtures/banking/'.$fixture));
        $service = StatementImportService::make();
        $draft = ParserRegistry::default()->find($text)->parse($text, []);

        return $service->stage($draft, $service->resolveAccount($draft, null), null, null);
    }

    public function test_asa_dug_se_vidi_iako_je_stanje_racuna_nula(): void
    {
        $acc = $this->account('ASA KM', 'BAM', null, '1340010000001140', $this->asa); // upisan bez crtica

        $this->assertSame('accepted', $this->stageFixture('asa_v1.txt')->import_outcome);
        $position = (new CreditPosition())->forAccount($acc, '2026-01-14');

        $this->assertSame(['0.0000', '55211.5900', '100000.0000', '44788.4100'], [$position['own_funds'], $position['debt'], $position['limit'], $position['free_overdraft']]);
        $kinds = Transaction::orderBy('id')->pluck('kind')->all();
        $this->assertSame(['external', 'external', 'loan_principal', 'external', 'fee'], $kinds, 'otkup od kurira i plaćanje u inostranstvo nisu vlastiti prenos');
    }

    public function test_provizija_po_terminalu_je_trosak_a_kartica_priliv(): void
    {
        $this->account('NLB KM', 'BAM', null, '562-004-00000011-18');
        $this->assertSame('accepted', $this->stageFixture('nlb_promet_v1.txt')->import_outcome);
        $this->assertSame(['external', 'external', 'fee', 'external'], Transaction::orderBy('id')->pluck('kind')->all());
    }

    public function test_povrat_kupcu_i_kartica_istog_iznosa_nisu_interni_prenos(): void
    {
        $nlb = $this->account('NLB KM', 'BAM', '0.00');
        $asa = $this->account('ASA KM', 'BAM', '500.00', null, $this->asa);
        $this->importDraft($this->draft($nlb, '1', '2026-03-02', '0.00', [['date' => '2026-03-02', 'credit' => '90.00', 'desc' => 'Term ID XX1', 'name' => 'NLB RB-OPSTI NALOG']]), $nlb);
        $this->importDraft($this->draft($asa, '1', '2026-03-02', '500.00', [['date' => '2026-03-02', 'debit' => '90.00', 'desc' => 'povrat sredstava', 'name' => 'Neki Kupac']]), $asa);

        $this->assertSame(0, (new TransferMatcher())->match($this->org->id)['internal_transfers']);
        $this->assertSame(2, Transaction::where('kind', 'external')->count());
    }

    public function test_fajlovi_se_uvoze_po_datumu_a_ne_po_nazivu(): void
    {
        $pdf = new class(new SimplePdfTextExtractor(), new PopplerTextExtractor(null), new SmalotTextExtractor()) extends PdfText
        {
            public function extract(string $path): \App\Domain\Banking\Pdf\PdfTextResult
            {
                $text = strtr(file_get_contents(base_path('tests/Fixtures/banking/nlb_promet_v1.txt')), $path === 'a' ? ['14.01.2026' => '01.02.2026'] : []);

                return new \App\Domain\Banking\Pdf\PdfTextResult($text, 1, 'test');
            }
        };
        $service = new StatementImportService(ParserRegistry::default(), $pdf, new StatementControls(), new FxConverter(), new TransactionClassifier(), new Audit());

        $this->assertSame(['b', 'a', 'x'], $service->importOrder(['x' => 'x', 'a' => 'a', 'b' => 'b'], ['x' => 'x.csv', 'a' => 'NLB_01-02-2026.pdf', 'b' => 'NLB_14-01-2026.pdf']));
        $this->assertSame(0, Statement::count());
    }
}
