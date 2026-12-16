<?php

namespace Tests\Feature\Banking;

use App\Domain\Banking\Pdf\PdfText;
use App\Domain\Banking\StatementImportService;
use App\Domain\Banking\TransferMatcher;
use App\Models\Transaction;

/**
 * Integracioni test na stvarnim izvodima iz samples/private (nisu u repozitoriju). Preskače se kad fajlova nema.
 * Provjerava samo strukturu i kontrole, ne stvarne iznose.
 */
class RealSamplesTest extends BankingTestCase
{
    private function samples(): array
    {
        $dir = base_path('samples/private');
        $files = glob($dir.'/Izvod-*.pdf') ?: [];
        sort($files, SORT_NATURAL);

        return $files;
    }

    public function test_stvarni_nlb_pdf_izvodi_prolaze_kroz_cijeli_uvoz(): void
    {
        $files = $this->samples();
        if ($files === []) {
            $this->markTestSkipped('Nema stvarnih izvoda u samples/private.');
        }
        $text = PdfText::make()->extract($files[0]);
        $this->assertSame('simple', $text->extractor, 'Vlastiti ekstraktor mora čitati NLB AS-PDF bez vanjskih alata');
        preg_match('/Racun:\s*(\S+)/', $text->text, $m);
        $acc = $this->account('NLB USD', 'USD', null, $m[1]);

        $service = StatementImportService::make();
        foreach ($files as $file) {
            $statement = $service->import($file, null, null, 'upload');
            $this->assertSame($acc->id, $statement->bank_account_id);
            $this->assertNotNull($statement->opening_balance);
            $this->assertNotNull($statement->closing_balance);
            $this->assertNotEmpty($statement->lines);
            $failed = array_column($statement->failedControls(), 'code');
            // između 03.04 (br. 8) i 30.04 (br. 11) nedostaju izvodi 9 i 10, pa redni broj i veza stanja smiju pasti; jednačina stanja ne smije
            $this->assertNotContains('balance_equation', $failed, 'Jednačina stanja na '.basename($file));
            $this->assertNotContains('lines_sum_debit', $failed);
            $this->assertNotContains('lines_sum_credit', $failed);
            $this->assertNotContains('amounts_readable', $failed);
        }
        foreach ($statement->lines as $line) {
            $this->assertArrayHasKey('debit_bam', $line->raw, 'KM protivvrijednost mora biti sačuvana');
        }
        $accepted = \App\Models\Statement::where('status', 'accepted')->count();
        $this->assertGreaterThanOrEqual(1, $accepted);
        foreach (Transaction::all() as $tx) {
            $this->assertSame('USD', $tx->currency);
            $this->assertNotNull($tx->amount_bam);
        }
        (new TransferMatcher())->match($this->org->id);
        $this->assertTrue(true);
    }

    public function test_stvarni_dnevni_izvodi_prolaze_sve_kontrole(): void
    {
        $files = glob(base_path('samples/private/*{_14-12-2026,_15-12-2026,_083_BAM}.pdf'), GLOB_BRACE) ?: [];
        if ($files === []) {
            $this->markTestSkipped('Nema dnevnih izvoda u samples/private.');
        }
        $service = StatementImportService::make();
        foreach ($service->importOrder($files) as $key) {
            $text = PdfText::make()->extract($files[$key])->text;
            $draft = \App\Domain\Banking\Parsers\ParserRegistry::default()->find($text)->parse($text, []);
            if (! \App\Models\BankAccount::where('account_number', $draft->accountNumber)->exists()) {
                $this->account($draft->bankCode.' KM', 'BAM', null, $draft->accountNumber);
            }
            $this->assertSame('accepted', $service->import($files[$key])->import_outcome, basename($files[$key]));
        }
    }

    public function test_stvarni_csv_izvoz_se_cita(): void
    {
        $file = base_path('samples/private/73.csv');
        if (! is_file($file)) {
            $this->markTestSkipped('Nema CSV izvoza u samples/private.');
        }
        $acc = $this->account('ASA KM', 'BAM', null, '88888888', $this->asa);
        $statement = StatementImportService::make()->import($file, $acc, null, 'upload');
        $this->assertSame('needs_review', $statement->import_outcome, 'CSV bez stanja ne može proći sve kontrole automatski');
        $this->assertCount(6, $statement->lines);
    }
}
