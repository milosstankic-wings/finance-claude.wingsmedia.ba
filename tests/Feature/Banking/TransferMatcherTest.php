<?php

namespace Tests\Feature\Banking;

use App\Domain\Banking\CashflowSummary;
use App\Domain\Banking\TransferMatcher;
use App\Models\Transaction;
use App\Models\TransferLink;

/**
 * Codex testovi 3 i 4: interni prenos ne mijenja konsolidovani tok; kredit nije prodaja; otplata glavnice
 * utiče na novac, ne na poslovni rashod; konverzija + plaćanje iz deviza = jedan eksterni odliv + naknada;
 * kursna razlika bez kretanja valute nije tok.
 */
class TransferMatcherTest extends BankingTestCase
{
    /** Codex test 3: interni prenos 67.000 KM ne mijenja konsolidovani tok. */
    public function test_interni_prenos_67000_ne_mijenja_konsolidovani_tok(): void
    {
        $nlb = $this->account('NLB KM', 'BAM', '100000.00', '11111111');
        $asa = $this->account('ASA KM', 'BAM', '5000.00', '22222222', $this->asa);
        $this->importDraft($this->draft($nlb, '1', '2026-03-02', '100000.00', [
            ['date' => '2026-03-02', 'credit' => '12000.00', 'desc' => 'UPLATA PO RN 26-3000-000001', 'name' => 'Kupac'],
            ['date' => '2026-03-02', 'debit' => '67000.00', 'desc' => 'Prenos na vlastiti racun ASA', 'name' => 'Test org'],
        ]), $nlb);
        $this->importDraft($this->draft($asa, '1', '2026-03-03', '5000.00', [
            ['date' => '2026-03-03', 'credit' => '67000.00', 'desc' => 'Prenos sredstava', 'name' => 'Test org'],
            ['date' => '2026-03-03', 'debit' => '4000.00', 'desc' => 'Plaćanje dobavljaču', 'name' => 'Dobavljač'],
        ]), $asa);

        $counts = (new TransferMatcher())->match($this->org->id);
        $summary = CashflowSummary::consolidated($this->org->id, '2026-03-01', '2026-03-31');

        $this->assertSame(1, $counts['internal_transfers']);
        $this->assertSame(1, TransferLink::count());
        $this->assertSame('12000.0000', $summary['inflows_external']);
        $this->assertSame('4000.0000', $summary['outflows_external']);
        $this->assertSame('8000.0000', $summary['net_external']);
        $this->assertSame('67000.0000', $summary['internal_transfers']);
        $this->assertSame('8000.0000', $summary['cash_change']);
        $this->assertSame('internal', Transaction::where('amount', '-67000.0000')->value('flow_class'));
    }

    /** Codex test 3: kredit 100.000 ne povećava prodaju; otplata glavnice 90.000 utiče na novac, ne na poslovni rashod. */
    public function test_kredit_nije_prodaja_a_otplata_glavnice_nije_poslovni_rashod(): void
    {
        $nlb = $this->account('NLB KM', 'BAM', '20000.00', '11111111');
        $this->importDraft($this->draft($nlb, '1', '2026-03-02', '20000.00', [
            ['date' => '2026-03-02', 'credit' => '100000.00', 'desc' => 'Isplata kredita po ugovoru 12/26', 'name' => 'NLB Banka'],
            ['date' => '2026-03-02', 'credit' => '3000.00', 'desc' => 'UPLATA PO RN 26-3000-000002', 'name' => 'Kupac'],
            ['date' => '2026-03-02', 'debit' => '90000.00', 'desc' => 'Otplata glavnice kredita', 'name' => 'NLB Banka'],
            ['date' => '2026-03-02', 'debit' => '850.00', 'desc' => 'Kamata po kreditu', 'name' => 'NLB Banka'],
            ['date' => '2026-03-02', 'debit' => '500.00', 'desc' => 'Plaćanje najma', 'name' => 'Najmodavac'],
        ]), $nlb);

        $summary = CashflowSummary::consolidated($this->org->id, '2026-03-01', '2026-03-31');

        $this->assertSame('3000.0000', $summary['inflows_external'], 'Kredit 100.000 ne smije biti u eksternim prilivima');
        $this->assertSame('100000.0000', $summary['loan_drawdowns']);
        $this->assertSame('90000.0000', $summary['loan_principal']);
        $this->assertSame('1350.0000', $summary['outflows_external'], 'Glavnica nije poslovni rashod; kamata i najam jesu');
        $this->assertSame('850.0000', $summary['interest']);
        $this->assertSame('11650.0000', $summary['cash_change'], 'Novac se mijenja i za glavnicu i za kredit: 20.000 + 100.000 + 3.000 − 90.000 − 850 − 500 − 20.000');
        $this->assertSame('financing', Transaction::where('amount', '-90000.0000')->value('flow_class'));
    }

    /** Codex test 4: konverzija i plaćanje iz deviza daju jedan eksterni odliv plus naknadu. */
    public function test_konverzija_i_placanje_iz_deviza_su_jedan_eksterni_odliv_plus_naknada(): void
    {
        $km = $this->account('NLB KM', 'BAM', '50000.00', '11111111');
        $eur = $this->account('NLB EUR', 'EUR', '0.00', '33333333');
        $this->importDraft($this->draft($km, '1', '2026-03-05', '50000.00', [
            ['date' => '2026-03-05', 'debit' => '19558.30', 'desc' => 'Kupovina deviza 10.000,00 EUR', 'name' => 'NLB Banka'],
            ['date' => '2026-03-05', 'debit' => '25.00', 'desc' => 'Naknada za konverziju', 'name' => 'NLB Banka'],
        ]), $km);
        $this->importDraft($this->draft($eur, '1', '2026-03-05', '0.00', [
            ['date' => '2026-03-05', 'credit' => '10000.00', 'desc' => 'Konverzija iz KM', 'name' => 'Test org'],
            ['date' => '2026-03-05', 'debit' => '10000.00', 'desc' => 'Plaćanje po predračunu PR-77', 'name' => 'Vesna d.o.o.'],
        ]), $eur);

        $counts = (new TransferMatcher())->match($this->org->id);
        $summary = CashflowSummary::consolidated($this->org->id, '2026-03-01', '2026-03-31');

        $this->assertSame(1, $counts['fx_conversions']);
        $link = TransferLink::first();
        $this->assertSame('fx_conversion', $link->type);
        $this->assertNotNull($link->fee_transaction_id);
        $this->assertSame('1.95583000', $link->fx_rate);
        $this->assertSame('0.0000', $link->conversion_cost_bam, 'Kupovina po fiksnom kursu nema skriveni trošak konverzije');
        $this->assertSame('19583.3000', $summary['outflows_external'], 'Jedan eksterni odliv 19.558,30 KM (10.000 EUR) + naknada 25 KM');
        $this->assertSame('25.0000', $summary['fees']);
        $this->assertSame('19558.3000', $summary['fx_conversions']);
        $this->assertSame('0.0000', $summary['inflows_external']);
    }

    /** Codex test 4: kursna razlika bez kretanja valute nije novčani tok. */
    public function test_kursna_razlika_bez_kretanja_valute_nije_tok(): void
    {
        $usd = $this->account('NLB USD', 'USD', '41.11', '44444444');
        $this->importDraft($this->draft($usd, '11', '2026-04-30', '41.11', [
            ['date' => '2026-04-30', 'debit' => '0.00', 'credit' => '0.00', 'desc' => 'Obracun kursnih razlika', 'raw' => ['debit_bam' => '1.38', 'credit_bam' => '0.00']],
        ]), $usd);

        $summary = CashflowSummary::consolidated($this->org->id, '2026-04-01', '2026-04-30');

        $this->assertSame('0.0000', $summary['outflows_external']);
        $this->assertSame('0.0000', $summary['cash_change']);
        $this->assertSame('-1.3800', $summary['noncash_bam']);
    }

    public function test_rucna_klasifikacija_korisnika_se_ne_prepisuje(): void
    {
        $nlb = $this->account('NLB KM', 'BAM', '20000.00', '11111111');
        $this->importDraft($this->draft($nlb, '1', '2026-03-02', '20000.00', [
            ['date' => '2026-03-02', 'debit' => '5000.00', 'desc' => 'Isplata dobiti vlasniku', 'name' => 'Vlasnik'],
        ]), $nlb);
        $tx = Transaction::first();
        $this->assertSame('owner', $tx->kind);

        $tx->update(['kind' => 'external', 'flow_class' => 'operating', 'classified_by' => 'user']);
        (new \App\Domain\Banking\TransactionClassifier())->apply($tx);
        $this->assertSame('external', $tx->kind);
    }
}
