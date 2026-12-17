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

    public function test_kupovina_deviza_i_placanje_po_istoj_referenci_su_jedan_trosak(): void
    {
        $km = $this->account('ASA KM', 'BAM', '9000.00', '134-001-00000011-40', $this->asa);
        $this->account('ASA USD', 'USD', null, '134-001-00000011-58', $this->asa);
        $this->importDraft($this->draft($km, '9', '2026-07-13', '9000.00', [
            ['date' => '2026-07-13', 'debit' => '15.00', 'desc' => 'Konverzija ref 73100000220'],
            ['date' => '2026-07-13', 'debit' => '8700.00', 'desc' => 'Prijenos sredstava za pokriće po ino placanju za referencu 073100000220 / STRANI, INC.', 'name' => 'STRANI, INC.'],
        ]), $km);
        $this->assertSame('accepted', $this->stageFixture('asa_devizni_v1.txt')->import_outcome);
        (new TransferMatcher())->match($this->org->id);

        $this->assertSame(['fee', 'fx_conversion', 'fx_conversion', 'external'], Transaction::orderBy('id')->pluck('kind')->all());
        $paid = Transaction::where('kind', 'external')->sole();
        $this->assertEqualsWithDelta(-8700, (float) $paid->amount_bam, 0.01, 'vrijednost u KM je ono što je stvarno plaćeno');
    }

    public function test_konverzija_po_opisu_trazi_i_odgovarajuci_iznos(): void
    {
        $km = $this->account('KM', 'BAM', '9000.00');
        $eur = $this->account('EUR', 'EUR', '0.00');
        $this->importDraft($this->draft($km, '1', '2026-03-02', '9000.00', [['date' => '2026-03-02', 'debit' => '15.00', 'desc' => 'Menjacnica'], ['date' => '2026-03-02', 'debit' => '1955.83', 'desc' => 'Menjacnica']]), $km);
        $this->importDraft($this->draft($eur, '1', '2026-03-02', '0.00', [['date' => '2026-03-02', 'credit' => '1000.00', 'desc' => 'Menjacnica']]), $eur);

        $this->assertSame(1, (new TransferMatcher())->match($this->org->id)['fx_conversions']);
        $this->assertNull(Transaction::where('amount', '-15')->sole()->transfer_link_id);
    }

    public function test_nlb_dug_po_okvirnom_kreditu_se_racuna_od_dana_kad_je_vracen(): void
    {
        $acc = $this->account('NLB KM', 'BAM', null, '562-004-00000011-18');
        $stage = function (string $no, string $date, string $open, array $lines) use ($acc) {
            $draft = $this->draft($acc, $no, $date, $open, $lines);
            $draft->parser = 'nlb_promet_pdf_v1';
            $draft->meta['credit_limit'] = '100000.0000';

            return StatementImportService::make()->stage($draft, $acc, null, null);
        };
        $this->assertNull($stage('1', '2026-03-02', '500.00', [['date' => '2026-03-02', 'debit' => '500.00', 'desc' => 'faktura']])->credit_drawn, 'nepoznato nije nula');
        $this->assertSame('0.0000', $stage('2', '2026-03-03', '0.00', [['date' => '2026-03-03', 'credit' => '300.00', 'desc' => 'uplata']])->credit_drawn);
        $stage('3', '2026-03-04', '300.00', [['date' => '2026-03-04', 'credit' => '700.00', 'desc' => 'Automatsko koriscenje okvirnog kredita, ugovor 1'], ['date' => '2026-03-04', 'debit' => '1000.00', 'desc' => 'faktura']]);
        $stage('4', '2026-03-05', '0.00', [['date' => '2026-03-05', 'credit' => '200.00', 'desc' => 'uplata'], ['date' => '2026-03-05', 'debit' => '200.00', 'desc' => 'Automatsko zatvaranje duga po okvirnom kreditu, ugovor 1']]);

        $this->assertSame('500.0000', (new CreditPosition())->forAccount($acc, '2026-03-05')['debt']);
        $this->assertSame(['loan_drawdown', 'loan_principal'], Transaction::where('description', 'like', '%okvirn%')->orderBy('id')->pluck('kind')->all());
    }

    public function test_racun_se_otvara_prema_najstarijem_izvodu_samo_za_nasu_firmu(): void
    {
        $pdf = new class(new SimplePdfTextExtractor(), new PopplerTextExtractor(null), new SmalotTextExtractor()) extends PdfText
        {
            public function extract(string $path): \App\Domain\Banking\Pdf\PdfTextResult
            {
                return new \App\Domain\Banking\Pdf\PdfTextResult(strtr(file_get_contents(base_path('tests/Fixtures/banking/nlb_promet_v1.txt')), str_contains($path, 'novi') ? ['14.01.2026' => '01.02.2026', '1,000.00 ' => '7,000.00 '] : []), 1, 'test');
            }
        };
        $service = new StatementImportService(ParserRegistry::default(), $pdf, new StatementControls(), new FxConverter(), new TransactionClassifier(), new Audit());
        $this->org->update(['name' => 'Tuđa Firma', 'is_default' => true]);
        $this->assertSame([], $service->createMissingAccounts(['stari_BAM_1.pdf']));

        $this->org->update(['name' => 'Primjer doo Brčko']);
        $created = $service->createMissingAccounts(['novi_BAM_2.pdf', 'stari_BAM_1.pdf']);
        $this->assertCount(1, $created);
        $this->assertSame(['562-004-00000011-18', 'BAM', '1000.0000', '2026-01-13'], [$created[0]->account_number, $created[0]->currency, $created[0]->fresh()->opening_balance, $created[0]->opening_balance_date->toDateString()]);
        $this->assertSame([], $service->createMissingAccounts(['stari_BAM_1.pdf']));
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
