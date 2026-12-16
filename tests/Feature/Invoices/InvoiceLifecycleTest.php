<?php

namespace Tests\Feature\Invoices;

use App\Domain\Invoices\Exceptions\ConcurrentModification;
use App\Domain\Invoices\Exceptions\FourEyesViolation;
use App\Domain\Invoices\Exceptions\InvalidTransition;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Partners\PartnerService;
use App\Domain\Settings\Settings;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\InvoiceStatusHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceLifecycleTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private InvoiceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        $this->service = app(InvoiceService::class);
    }

    public function test_puni_tok_statusa_sa_istorijom_i_revizijom(): void
    {
        $inv = $this->service->create($this->invoiceData(), $this->ena);
        $this->assertSame(InvoiceStatus::RECEIVED, $inv->status);
        $this->assertSame('INV/1', $inv->normalized_number);
        $this->assertSame((int) now()->format('Y'), $inv->fiscal_year);

        $inv = $this->service->verify($inv, $this->ena);
        $inv = $this->service->submitForApproval($inv, $this->ena);
        $this->assertSame(InvoiceStatus::AWAITING_APPROVAL, $inv->status);
        $inv = $this->service->approve($inv, $this->milos, 'OK');
        $this->assertSame(InvoiceStatus::APPROVED, $inv->status);
        $this->assertSame($this->milos->id, $inv->approved_by);
        $inv = $this->service->markPaymentPlanned($inv, $this->ena);
        $this->assertSame(InvoiceStatus::PAYMENT_PLANNED, $inv->status);

        $this->assertSame(['received', 'verified', 'awaiting_approval', 'approved', 'payment_planned'],
            InvoiceStatusHistory::where('invoice_id', $inv->id)->orderBy('id')->pluck('to_status')->all());
        $this->assertGreaterThanOrEqual(5, AuditLog::where('auditable_id', $inv->id)->where('auditable_type', Invoice::class)->count());
        $this->assertSame(5, $inv->lock_version, 'Unos je 1, svaki od četiri prelaza uvećava lock');
    }

    public function test_nedozvoljen_prelaz_baca_izuzetak(): void
    {
        $inv = $this->service->create($this->invoiceData(), $this->ena);
        $this->expectException(InvalidTransition::class);
        $this->service->approve($inv, $this->milos);
    }

    public function test_cetiri_oka_ena_ne_moze_odobriti_svoj_unos(): void
    {
        $inv = $this->service->create($this->invoiceData(), $this->ena);
        $inv = $this->service->submitForApproval($this->service->verify($inv, $this->ena), $this->ena);
        $this->expectException(FourEyesViolation::class);
        $this->service->approve($inv, $this->ena);
    }

    /** Codex test 7: istovremena potvrda dvije osobe ne može proizvesti duplo odobrenje. */
    public function test_istovremena_potvrda_dvije_osobe_ne_daje_duplo_odobrenje(): void
    {
        $inv = $this->service->create($this->invoiceData(), $this->ena);
        $inv = $this->service->submitForApproval($this->service->verify($inv, $this->ena), $this->ena);

        $copyA = Invoice::find($inv->id);
        $copyB = Invoice::find($inv->id);
        $this->service->approve($copyA, $this->milos);

        $this->expectException(ConcurrentModification::class);
        $this->service->approve($copyB, $this->knjigovodja);
    }

    public function test_razlika_u_zbiru_blokira_potvrdu_dok_se_ne_objasni(): void
    {
        $inv = $this->service->create($this->invoiceData(['gross_amount' => '1200.00', 'tax_amount' => '170.00', 'lines' => [
            ['name' => 'A', 'quantity' => '10', 'unit_price' => '100', 'amount' => '1000.00'],
        ]]), $this->ena);
        $this->assertNotNull($inv->sum_mismatch_note);
        try {
            $this->service->verify($inv, $this->ena);
            $this->fail('Potvrda je morala biti blokirana');
        } catch (InvoiceRuleViolation $e) {
            $this->assertStringContainsString('Zbir stavki', $e->getMessage());
        }
        $inv = $this->service->verify($inv->fresh(), $this->ena, 'Dobavljač zaračunao transport 30,00 bez stavke');
        $this->assertSame(InvoiceStatus::VERIFIED, $inv->status);
        $this->assertStringStartsWith('Objašnjeno:', $inv->sum_mismatch_note);
    }

    public function test_zbir_se_slaze_po_zaokruzivanju(): void
    {
        $inv = $this->service->create($this->invoiceData(['gross_amount' => '1170.00', 'tax_amount' => '170.00', 'lines' => [
            ['name' => 'A', 'quantity' => '3', 'unit_price' => '333.3333', 'amount' => '999.9999'],
        ]]), $this->ena);
        $this->assertNull($inv->sum_mismatch_note);
        $this->assertTrue($inv->lines_complete);
    }

    /** Codex test 7: drugačiji IBAN blokira potvrdu i odobrenje. */
    public function test_promjena_racuna_dobavljaca_blokira_potvrdu_i_odobrenje(): void
    {
        $partners = app(PartnerService::class);
        $old = $partners->registerBankAccount($this->supplier, 'SI56 0000 0000 0000 001', $this->ena);
        $partners->verifyBankAccount($old, $this->milos);
        $new = $partners->registerBankAccount($this->supplier, 'SI56 9999 9999 9999 999', $this->ena);
        $this->assertSame('unverified', $new->status);

        $inv = $this->service->create($this->invoiceData(['partner_bank_account_id' => $new->id]), $this->ena);
        try {
            $this->service->verify($inv, $this->ena);
            $this->fail('Potvrda je morala biti blokirana zbog promjene računa');
        } catch (InvoiceRuleViolation $e) {
            $this->assertStringContainsString('Nezavisna provjera', $e->getMessage());
        }
        $partners->verifyBankAccount($new, $this->milos);
        $inv = $this->service->verify($inv->fresh(), $this->ena);
        $this->assertSame(InvoiceStatus::VERIFIED, $inv->status);
    }

    public function test_prvi_racun_partnera_ne_blokira(): void
    {
        $acc = app(PartnerService::class)->registerBankAccount($this->supplier, 'SI56 0000 0000 0000 001', $this->ena);
        $inv = $this->service->create($this->invoiceData(['partner_bank_account_id' => $acc->id]), $this->ena);
        $this->assertSame(InvoiceStatus::VERIFIED, $this->service->verify($inv, $this->ena)->status);
    }

    public function test_wings_media_ne_moze_biti_sopstveni_dobavljac(): void
    {
        $self = $this->partner('Wings Media d.o.o.', '4600000000000');
        $this->expectException(InvoiceRuleViolation::class);
        $this->service->create($this->invoiceData(['partner_id' => $self->id]), $this->ena);
    }

    /** Codex test 7: nečitljiv iznos nikad nije nula. */
    public function test_necitljiv_iznos_se_ne_prihvata_kao_nula(): void
    {
        $this->expectException(InvoiceRuleViolation::class);
        $this->service->create($this->invoiceData(['gross_amount' => '??']), $this->ena);
    }

    public function test_storno_cuva_original_i_pravi_korekciju_kao_novu_verziju(): void
    {
        $inv = $this->service->create($this->invoiceData(['number' => '26-3000-000401']), $this->ena);
        $fix = $this->service->cancel($inv, $this->milos, 'Pogrešan iznos', ['gross_amount' => '990.00']);
        $inv->refresh();
        $this->assertSame(InvoiceStatus::CANCELLED, $inv->status);
        $this->assertNotNull($inv->cancelled_at);
        $this->assertSame(2, $fix->version);
        $this->assertSame($inv->id, $fix->corrects_invoice_id);
        $this->assertSame($inv->normalized_number, $fix->normalized_number);
        $this->assertSame('990.0000', $fix->gross_amount);
        $this->assertSame(2, Invoice::count());
    }

    public function test_prag_odobrenja_null_znaci_da_sve_trazi_odobrenje(): void
    {
        $inv = $this->service->create($this->invoiceData(['currency' => 'BAM', 'gross_amount' => '10.00']), $this->ena);
        $this->assertTrue($this->service->requiresApproval($inv));
    }

    public function test_ispod_praga_se_odobrava_automatski_a_bez_kursa_ne(): void
    {
        app(Settings::class)->set(Settings::APPROVAL_THRESHOLD_BAM, '500.00', $this->org->id, $this->milos->id, 'test');
        $small = $this->service->create($this->invoiceData(['currency' => 'BAM', 'gross_amount' => '100.00']), $this->ena);
        $small = $this->service->submitForApproval($this->service->verify($small, $this->ena), $this->ena);
        $this->assertSame(InvoiceStatus::APPROVED, $small->status);
        $this->assertNull($small->approved_by);

        $eurNoRate = $this->service->create($this->invoiceData(['currency' => 'EUR', 'gross_amount' => '100.00', 'number' => 'INV-2']), $this->ena);
        $this->assertTrue($this->service->requiresApproval($eurNoRate));
    }

    public function test_knjigovodja_uskladjuje_sa_knjigovodstvom(): void
    {
        $inv = $this->service->create($this->invoiceData(), $this->ena);
        $inv = $this->service->approve($this->service->submitForApproval($this->service->verify($inv, $this->ena), $this->ena), $this->milos);
        $inv = $this->service->refreshPaymentStatus($inv);
        $this->assertSame(InvoiceStatus::APPROVED, $inv->status);
        $this->expectException(InvalidTransition::class);
        $this->service->markReconciled($inv, $this->knjigovodja);
    }
}
