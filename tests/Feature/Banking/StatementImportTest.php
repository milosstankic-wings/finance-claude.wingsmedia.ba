<?php

namespace Tests\Feature\Banking;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\ImportException;
use App\Domain\Banking\StatementImportService;
use App\Models\Statement;
use App\Models\StoredFile;
use App\Models\Transaction;

class StatementImportTest extends BankingTestCase
{
    public function test_ispravan_izvod_se_prihvata_i_pravi_transakcije(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '10000.00');
        $draft = $this->draft($acc, '1', '2026-02-02', '10000.00', [
            ['date' => '2026-02-02', 'credit' => '1500.00', 'desc' => 'UPLATA PO RN 26-3000-000125', 'name' => 'Kupac A'],
            ['date' => '2026-02-02', 'debit' => '300.00', 'desc' => 'Plaćanje dobavljaču', 'name' => 'Dobavljač B'],
        ]);

        $statement = $this->importDraft($draft, $acc);

        $this->assertSame('accepted', $statement->import_outcome);
        $this->assertSame('accepted', $statement->status);
        $this->assertSame('11200.0000', $statement->closing_balance);
        $this->assertCount(2, $statement->transactions);
        $tx = Transaction::where('amount', '1500.0000')->first();
        $this->assertSame('1500.0000', $tx->amount_bam);
        $this->assertSame('external', $tx->kind);
        $this->assertSame('operating', $tx->flow_class);
        $this->assertSame('-300.0000', Transaction::where('counterparty_name', 'Dobavljač B')->value('amount'));
    }

    public function test_ponovni_uvoz_istog_izvoda_ne_mijenja_iznose(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '10000.00');
        $draft = $this->draft($acc, '1', '2026-02-02', '10000.00', [['date' => '2026-02-02', 'credit' => '1500.00', 'desc' => 'Uplata']]);
        $first = $this->importDraft($draft, $acc);
        $second = $this->importDraft($this->draft($acc, '1', '2026-02-02', '10000.00', [['date' => '2026-02-02', 'credit' => '1500.00', 'desc' => 'Uplata']]), $acc);

        $this->assertSame('duplicate', $second->import_outcome);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Statement::count());
        $this->assertSame(1, Transaction::count());
        $this->assertSame('1500.0000', Transaction::sum('amount') === null ? null : bcadd((string) Transaction::sum('amount'), '0', 4));
    }

    public function test_greska_u_zbiru_ide_na_provjeru_bez_transakcija(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '10000.00');
        $draft = $this->draft($acc, '1', '2026-02-02', '10000.00', [['date' => '2026-02-02', 'credit' => '1500.00']], closing: '11000.00');

        $statement = $this->importDraft($draft, $acc);

        $this->assertSame('needs_review', $statement->import_outcome);
        $this->assertSame(0, Transaction::count());
        $codes = array_column($statement->failedControls(), 'code');
        $this->assertContains('balance_equation', $codes);
        $failed = collect($statement->failedControls())->firstWhere('code', 'balance_equation');
        $this->assertSame('11500.0000', $failed['expected']);
        $this->assertSame('11000.0000', $failed['actual']);
    }

    public function test_isti_broj_drugaciji_sadrzaj_trazi_provjeru_a_original_ostaje(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '10000.00');
        $this->importDraft($this->draft($acc, '1', '2026-02-02', '10000.00', [['date' => '2026-02-02', 'credit' => '1500.00']]), $acc);
        $other = $this->importDraft($this->draft($acc, '1', '2026-02-02', '10000.00', [['date' => '2026-02-02', 'credit' => '1600.00']]), $acc);

        $this->assertSame('needs_review', $other->import_outcome);
        $this->assertContains('same_number_different_content', array_column($other->failedControls(), 'code'));
        $this->assertSame(2, Statement::count());
        $this->assertSame(1, Transaction::count());
        $this->assertSame('1500.0000', Transaction::first()->amount);
    }

    public function test_preskocen_redni_broj_i_pogresno_pocetno_stanje_padaju_kontrole(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '10000.00');
        $this->importDraft($this->draft($acc, '1', '2026-02-02', '10000.00', [['date' => '2026-02-02', 'credit' => '1500.00']]), $acc);
        $third = $this->importDraft($this->draft($acc, '3', '2026-02-04', '11600.00', [['date' => '2026-02-04', 'debit' => '100.00']]), $acc);

        $codes = array_column($third->failedControls(), 'code');
        $this->assertContains('sequence_number', $codes);
        $this->assertContains('opening_matches_previous', $codes);
        $this->assertSame('needs_review', $third->status);
    }

    public function test_dvije_jednake_uplate_u_istom_izvodu_ostaju_dvije(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '0.00');
        $statement = $this->importDraft($this->draft($acc, '1', '2026-02-02', '0.00', [
            ['date' => '2026-02-02', 'credit' => '250.00', 'desc' => 'Uplata', 'name' => 'Kupac'],
            ['date' => '2026-02-02', 'credit' => '250.00', 'desc' => 'Uplata', 'name' => 'Kupac'],
        ]), $acc);

        $this->assertSame('accepted', $statement->status);
        $this->assertSame(2, Transaction::count());
    }

    public function test_devizni_izvod_koristi_km_protivvrijednost_sa_izvoda_a_revalorizacija_nije_tok(): void
    {
        $acc = $this->account('NLB USD', 'USD', '49.61');
        $statement = $this->importDraft($this->draft($acc, '8', '2026-04-03', '49.61', [
            ['date' => '2026-04-03', 'debit' => '3.50', 'desc' => 'Naplata troškova ino banke', 'raw' => ['debit_bam' => '5.90', 'credit_bam' => '0.00']],
            ['date' => '2026-04-03', 'debit' => '0.00', 'credit' => '0.00', 'desc' => 'Obracun kursnih razlika', 'raw' => ['debit_bam' => '1.38', 'credit_bam' => '0.00']],
        ]), $acc);

        $this->assertSame('accepted', $statement->status);
        $fee = Transaction::where('amount', '-3.5000')->first();
        $this->assertSame('-5.9000', $fee->amount_bam);
        $this->assertSame('fee', $fee->kind);
        $reval = Transaction::where('amount', '0.0000')->first();
        $this->assertSame('fx_revaluation', $reval->kind);
        $this->assertSame('noncash', $reval->flow_class);
        $this->assertSame('-1.3800', $reval->amount_bam);
    }

    public function test_eur_bez_protivvrijednosti_koristi_fiksni_kurs_a_nepoznata_valuta_ostaje_null(): void
    {
        $eur = $this->account('NLB EUR', 'EUR', '0.00');
        $this->importDraft($this->draft($eur, '1', '2026-03-01', '0.00', [['date' => '2026-03-01', 'credit' => '100.00']]), $eur);
        $this->assertSame('195.5830', Transaction::first()->amount_bam);

        $chf = $this->account('NLB CHF', 'CHF', '0.00');
        $this->importDraft($this->draft($chf, '1', '2026-03-01', '0.00', [['date' => '2026-03-01', 'credit' => '100.00']]), $chf);
        $this->assertNull(Transaction::where('currency', 'CHF')->first()->amount_bam);
    }

    public function test_nepoznat_racun_je_greska_a_ne_pogadjanje(): void
    {
        $this->account('NLB KM', 'BAM', '0.00', '11111111');
        $draft = new StatementDraft(accountNumber: '22222222', currency: 'BAM', statementNumber: '1', statementDate: '2026-02-02');

        $this->expectException(ImportException::class);
        StatementImportService::make()->resolveAccount($draft, null);
    }

    public function test_nagovjestaj_racuna_sa_pogresnom_valutom_je_greska(): void
    {
        $km = $this->account('NLB KM', 'BAM', '0.00');
        $draft = new StatementDraft(currency: 'USD', statementNumber: '1', statementDate: '2026-02-02');

        $this->expectException(ImportException::class);
        StatementImportService::make()->resolveAccount($draft, $km);
    }

    public function test_uvoz_iz_fajla_pamti_original_i_isti_fajl_je_duplikat(): void
    {
        $acc = $this->account('NLB USD', 'USD', '1250.00', '99900001');
        $path = __DIR__.'/../../Fixtures/banking/nlb_usd_v1.txt';
        $tmp = tempnam(sys_get_temp_dir(), 'izvod').'.txt';
        copy($path, $tmp);

        $service = StatementImportService::make();
        $first = $service->import($tmp, null, null, 'upload');
        $this->assertSame('accepted', $first->import_outcome);
        $this->assertSame('13', $first->statement_number);
        $this->assertSame(1, StoredFile::count());
        $this->assertSame('upload', StoredFile::first()->source);
        $this->assertSame(2, Transaction::count());

        $again = $service->import($tmp, null, null, 'mail');
        $this->assertSame('duplicate', $again->import_outcome);
        $this->assertSame(1, StoredFile::count());
        $this->assertSame(1, Statement::count());
        unlink($tmp);
    }

    public function test_prihvatanje_izvoda_s_greskama_trazi_izricitu_potvrdu(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '10000.00');
        $statement = $this->importDraft($this->draft($acc, '1', '2026-02-02', '10000.00', [['date' => '2026-02-02', 'credit' => '1500.00']], closing: '11000.00'), $acc);

        try {
            StatementImportService::make()->accept($statement);
            $this->fail('Očekivana greška');
        } catch (ImportException) {
        }
        $this->assertSame(0, Transaction::count());

        StatementImportService::make()->accept($statement, null, force: true);
        $this->assertSame('accepted', $statement->fresh()->status);
        $this->assertSame(1, Transaction::count());
    }
}
