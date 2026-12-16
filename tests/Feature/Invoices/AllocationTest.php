<?php

namespace Tests\Feature\Invoices;

use App\Domain\Invoices\AllocationService;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\InvoiceType;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Invoices\OrderLinking;
use App\Domain\Invoices\PaidNotReceived;
use App\Domain\Invoices\TotalExposure;
use App\Models\Allocation;
use App\Models\Invoice;
use App\Models\PurchaseOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AllocationTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private InvoiceService $invoices;

    private AllocationService $allocations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        $this->invoices = app(InvoiceService::class);
        $this->allocations = app(AllocationService::class);
    }

    private function approved(array $overrides): Invoice
    {
        $inv = $this->invoices->create($this->invoiceData($overrides), $this->ena);
        $inv = $this->invoices->submitForApproval($this->invoices->verify($inv, $this->ena), $this->ena);

        return $this->invoices->approve($inv, $this->milos);
    }

    /** Codex test 2: predračun 10.000 EUR, avans 3.000, konačna 10.000, uplata 2.000 → ostaje 5.000 EUR. */
    public function test_predracun_avans_konacna_i_uplata_ostavljaju_pet_hiljada(): void
    {
        $proforma = $this->approved(['type' => InvoiceType::PROFORMA, 'number' => 'PRO-1', 'gross_amount' => '10000.00']);
        $this->allocations->allocatePayment($proforma, $this->transaction('-3000.00'), '3000.00', $this->milos);
        $proforma->refresh();
        $this->assertSame('3000.0000', OpenAmount::paid($proforma));
        $this->assertSame('7000.0000', OpenAmount::of($proforma), 'Prije konačne: 3.000 plaćeno, 7.000 otvoreno');
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID, $proforma->status);

        $final = $this->approved(['type' => InvoiceType::FINAL, 'number' => 'INV-100', 'gross_amount' => '10000.00', 'related_invoice_id' => $proforma->id]);
        $this->assertSame('0.0000', OpenAmount::of($proforma->fresh()), 'Predračun s konačnom nije obaveza');
        $this->assertSame('10000.0000', OpenAmount::of($final));

        $applied = $this->allocations->applyRelatedAdvances($final, $this->milos);
        $this->assertCount(1, $applied);
        $this->assertSame('3000.0000', $applied[0]->amount);
        $this->assertSame('7000.0000', OpenAmount::of($final));

        $this->allocations->allocatePayment($final, $this->transaction('-2000.00'), '2000.00', $this->milos);
        $this->assertSame('5000.0000', OpenAmount::of($final->fresh()));
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID, $final->fresh()->status);

        $exposure = TotalExposure::payables($this->org);
        $this->assertSame('5000.0000', $exposure['EUR']['total_obligations'], 'Nikad 17.000 ili 20.000');
        $this->assertSame('0.0000', $exposure['EUR']['unused_advances']);

        // Povrat avansa 1.000 ponovo otvara 1.000 na predračunu (neiskorišćeni avans) i ne mijenja konačnu
        $this->allocations->reverse($applied[0], $this->milos, 'Pogrešna primjena');
        $this->assertSame('8000.0000', OpenAmount::of($final->fresh()));
        $this->assertSame('3000.0000', OpenAmount::unusedAdvance($proforma->fresh()));
    }

    public function test_povrat_avansa_i_storno_ponovo_otvaraju_odgovarajuci_iznos(): void
    {
        $advance = $this->approved(['type' => InvoiceType::ADVANCE, 'number' => 'AV-1', 'gross_amount' => '3000.00']);
        $pay = $this->allocations->allocatePayment($advance, $this->transaction('-3000.00'), '3000.00', $this->milos);
        $this->assertSame(InvoiceStatus::PAID, $advance->fresh()->status);
        $this->assertSame('3000.0000', OpenAmount::unusedAdvance($advance));

        $this->allocations->refund($advance, $this->transaction('1000.00'), '1000.00', $this->milos, 'Povrat dijela avansa');
        $this->assertSame('2000.0000', OpenAmount::unusedAdvance($advance->fresh()));
        $this->assertSame('1000.0000', OpenAmount::of($advance->fresh()));
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID, $advance->fresh()->status);

        $this->allocations->reverse($pay, $this->milos, 'Uplata pripada drugoj fakturi');
        $this->assertSame('0.0000', OpenAmount::unusedAdvance($advance->fresh()));
        $this->assertSame('4000.0000', OpenAmount::of($advance->fresh()), 'Storno uplate uz zadržan povrat: 3.000 + 1.000 otvoreno (povrat je stvarni odliv)');
        $this->assertSame(3, Allocation::where('invoice_id', $advance->id)->count(), 'Original se ne briše');
    }

    public function test_uplata_ne_smije_preci_otvoreni_iznos_bez_oznake_preplate(): void
    {
        $inv = $this->approved(['gross_amount' => '100.00']);
        $tx = $this->transaction('-150.00');
        $this->expectException(InvoiceRuleViolation::class);
        $this->allocations->allocatePayment($inv, $tx, '150.00', $this->milos);
    }

    public function test_preplata_je_dozvoljena_samo_izricito(): void
    {
        $inv = $this->approved(['gross_amount' => '100.00']);
        $this->allocations->allocatePayment($inv, $this->transaction('-150.00'), '150.00', $this->milos, 'overpayment');
        $this->assertSame('-50.0000', OpenAmount::of($inv->fresh()));
        $this->assertSame(InvoiceStatus::PAID, $inv->fresh()->status);
    }

    public function test_jedna_transakcija_za_vise_faktura_ne_prelazi_svoj_iznos(): void
    {
        $a = $this->approved(['number' => 'A', 'gross_amount' => '600.00']);
        $b = $this->approved(['number' => 'B', 'gross_amount' => '600.00']);
        $tx = $this->transaction('-1000.00');
        $this->allocations->allocatePayment($a, $tx, '600.00', $this->milos);
        $this->allocations->allocatePayment($b, $tx, '400.00', $this->milos);
        $this->assertSame('200.0000', OpenAmount::of($b->fresh()));
        $this->expectException(InvoiceRuleViolation::class);
        $this->allocations->allocatePayment($b, $tx, '100.00', $this->milos);
    }

    public function test_avans_se_ne_moze_primijeniti_preko_neiskoriscenog(): void
    {
        $advance = $this->approved(['type' => InvoiceType::ADVANCE, 'number' => 'AV-2', 'gross_amount' => '3000.00']);
        $this->allocations->allocatePayment($advance, $this->transaction('-3000.00'), '3000.00', $this->milos);
        $final = $this->approved(['type' => InvoiceType::FINAL, 'number' => 'F-2', 'gross_amount' => '10000.00']);
        $this->expectException(InvoiceRuleViolation::class);
        $this->allocations->applyAdvance($final, $advance, '3500.00', $this->milos);
    }

    public function test_knjizno_odobrenje_i_kompenzacija_umanjuju_bez_bankovnog_toka(): void
    {
        $inv = $this->approved(['gross_amount' => '1000.00']);
        $cn = $this->invoices->create($this->invoiceData(['type' => InvoiceType::CREDIT_NOTE, 'number' => 'KO-1', 'gross_amount' => '200.00']), $this->ena);
        $this->allocations->creditNote($inv, $cn, '200.00', $this->milos);
        $this->assertSame('800.0000', OpenAmount::of($inv->fresh()));
        $this->assertSame('0.0000', OpenAmount::paid($inv->fresh()), 'Odobrenje nije bankovni priliv');

        $receivable = $this->approved(['direction' => 'receivable', 'number' => 'IZ-1', 'gross_amount' => '300.00']);
        $this->allocations->offset($inv, $receivable, '300.00', $this->milos);
        $this->assertSame('500.0000', OpenAmount::of($inv->fresh()));
        $this->assertSame('0.0000', OpenAmount::of($receivable->fresh()));
    }

    public function test_storno_se_ne_moze_stornirati_niti_ponoviti(): void
    {
        $inv = $this->approved(['gross_amount' => '100.00']);
        $pay = $this->allocations->allocatePayment($inv, $this->transaction('-100.00'), '100.00', $this->milos);
        $rev = $this->allocations->reverse($pay, $this->milos, 'greška');
        $this->assertSame('100.0000', OpenAmount::of($inv->fresh()));
        $this->assertSame(InvoiceStatus::APPROVED, $inv->fresh()->status);
        try {
            $this->allocations->reverse($pay, $this->milos, 'opet');
            $this->fail('Ponovni storno mora biti odbijen');
        } catch (InvoiceRuleViolation) {
        }
        $this->expectException(InvoiceRuleViolation::class);
        $this->allocations->reverse($rev, $this->milos, 'storno storna');
    }

    public function test_placena_roba_koja_nije_stigla(): void
    {
        $order = PurchaseOrder::create(['organization_id' => $this->org->id, 'partner_id' => $this->supplier->id, 'number' => 'PO-1', 'currency' => 'EUR', 'total_amount' => '10000.00']);
        $advance = $this->approved(['type' => InvoiceType::ADVANCE, 'number' => 'AV-3', 'gross_amount' => '4000.00']);
        $this->allocations->allocatePayment($advance, $this->transaction('-4000.00'), '4000.00', $this->milos);
        $linking = app(OrderLinking::class);
        $linking->linkInvoiceToOrder($advance, $order);

        $rows = PaidNotReceived::list($this->org);
        $this->assertCount(1, $rows);
        $this->assertSame('4000.0000', $rows[0]['outstanding']);

        $linking->recordReceipt($order, ['total_amount' => '2500.00', 'number' => 'PR-1']);
        $this->assertSame(PurchaseOrder::STATUS_PARTIALLY_RECEIVED, $order->fresh()->status);
        $this->assertSame('1500.0000', PaidNotReceived::list($this->org)[0]['outstanding']);

        $linking->recordReceipt($order, ['total_amount' => '7500.00', 'number' => 'PR-2']);
        $this->assertSame(PurchaseOrder::STATUS_RECEIVED, $order->fresh()->status);
        $this->assertCount(0, PaidNotReceived::list($this->org));
    }

    public function test_jedna_faktura_za_vise_brendova_i_vise_faktura_po_narudzbi(): void
    {
        $order = PurchaseOrder::create(['organization_id' => $this->org->id, 'partner_id' => $this->supplier->id, 'number' => 'PO-2', 'currency' => 'EUR', 'total_amount' => '3000.00']);
        $linking = app(OrderLinking::class);
        $a = $this->approved(['number' => 'M-1', 'gross_amount' => '2000.00', 'net_amount' => '2000.00', 'lines' => [
            ['name' => 'Coqui', 'amount' => '1200.00', 'brand' => 'Coqui'], ['name' => 'Bebuška', 'amount' => '800.00', 'brand' => 'Bebuška'],
        ]]);
        $b = $this->approved(['number' => 'M-2', 'gross_amount' => '1000.00', 'brand' => 'Coqui']);
        $linking->linkInvoiceToOrder($a, $order);
        $linking->linkInvoiceToOrder($b, $order);
        $this->assertSame(['Coqui' => '2200.0000', 'Bebuška' => '800.0000'], OrderLinking::invoicedByBrand($order));
    }
}
