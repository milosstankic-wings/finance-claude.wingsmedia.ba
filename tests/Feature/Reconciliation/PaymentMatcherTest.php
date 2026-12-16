<?php

namespace Tests\Feature\Reconciliation;

use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Reconciliation\PaymentMatcher;
use App\Domain\Settings\Settings;
use App\Models\Partner;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Codex 12: referenca + partner + valuta + iznos → automatski; djelimično ili nejasno → prijedlog; dvije jednake uplate ostaju dvije. */
class PaymentMatcherTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private Partner $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        $this->customer = $this->partner('Apoteka Zdravlje d.o.o.', 'BA111', 'EUR', ['is_customer' => true, 'is_supplier' => false]);
        app(\App\Domain\Partners\PartnerService::class)->verifyBankAccount(app(\App\Domain\Partners\PartnerService::class)->registerBankAccount($this->customer, 'BA39 1610 0000 0000 1001', $this->ena, ['currency' => 'EUR']), $this->milos, 'test');
    }

    private function receivable(string $number, string $amount, ?Partner $partner = null): \App\Models\Invoice
    {
        $service = app(InvoiceService::class);
        $invoice = $service->create($this->invoiceData(['direction' => 'receivable', 'number' => $number, 'gross_amount' => $amount, 'partner_id' => ($partner ?? $this->customer)->id]), $this->marko);
        $service->verify($invoice, $this->ena);
        $service->submitForApproval($invoice, $this->ena);
        $service->approve($invoice, $this->milos);

        return $invoice->fresh();
    }

    public function test_reference_partner_and_amount_match_is_applied_automatically(): void
    {
        $invoice = $this->receivable('26 3000 000172', '5682.88');
        $tx = $this->transaction('5682.88', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o. Tuzla', 'counterparty_account' => 'BA39 1610 0000 0000 1001', 'description' => 'UPLATA PO RN 26 3000 000172', 'kind' => 'external']);

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame(1, $r['auto_matched']);
        $this->assertSame('0.0000', OpenAmount::of($invoice->fresh()));
        $this->assertSame(PaymentMatcher::STATUS_MATCHED, $tx->fresh()->match_status);
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_amount_without_reference_is_only_a_suggestion(): void
    {
        $invoice = $this->receivable('INV-77', '1000.00');
        $tx = $this->transaction('1000.00', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o.', 'description' => 'Uplata', 'kind' => 'external']);

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame(0, $r['auto_matched']);
        $this->assertSame(1, $r['suggested']);
        $this->assertSame(PaymentMatcher::STATUS_SUGGESTED, $tx->fresh()->match_status);
        $candidates = app(PaymentMatcher::class)->suggest($tx->fresh());
        $this->assertCount(1, $candidates);
        $this->assertSame($invoice->id, $candidates->first()->invoice->id);
        $this->assertFalse($candidates->first()->isAutoEligible());
        $this->assertSame('1000.0000', OpenAmount::of($invoice->fresh()));
    }

    public function test_two_equal_payments_stay_two_and_second_is_not_forced(): void
    {
        $a = $this->receivable('A-1', '500.00');
        $b = $this->receivable('A-2', '500.00');
        $this->transaction('500.00', 'EUR', ['counterparty_account' => 'BA39 1610 0000 0000 1001', 'description' => 'RN A-1', 'kind' => 'external']);
        $this->transaction('500.00', 'EUR', ['counterparty_account' => 'BA39 1610 0000 0000 1001', 'description' => 'RN A-1', 'kind' => 'external']);

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame(1, $r['auto_matched'], 'samo prva uplata ide na A-1');
        $this->assertSame('0.0000', OpenAmount::of($a->fresh()));
        $this->assertSame('500.0000', OpenAmount::of($b->fresh()), 'druga uplata se ne gura na A-2 bez reference');
        $this->assertSame(2, Transaction::count());
    }

    public function test_partial_payment_is_suggested_and_manual_apply_leaves_invoice_open(): void
    {
        $invoice = $this->receivable('P-9', '1000.00');
        $tx = $this->transaction('400.00', 'EUR', ['counterparty_account' => 'BA39 1610 0000 0000 1001', 'description' => 'djelimicno po RN P-9', 'kind' => 'external']);
        $matcher = app(PaymentMatcher::class);

        $r = $matcher->run($this->org, $this->milos);
        $this->assertSame(0, $r['auto_matched']);
        $c = $matcher->suggest($tx->fresh())->first();
        $this->assertTrue($c->partial);
        $this->assertSame('400.0000', $c->amount);

        $matcher->apply($tx->fresh(), $invoice, $c->amount, $this->milos, 'potvrdio Miloš');
        $this->assertSame('600.0000', OpenAmount::of($invoice->fresh()));
        $this->assertSame('partially_paid', $invoice->fresh()->status);
        $this->assertSame(PaymentMatcher::STATUS_MATCHED, $tx->fresh()->match_status);
    }

    public function test_tolerance_setting_allows_small_bank_difference(): void
    {
        app(Settings::class)->set(Settings::AUTO_MATCH_TOLERANCE, '1.00', $this->org->id, $this->milos->id, 'test');
        $invoice = $this->receivable('T-5', '1000.00');
        $this->transaction('999.50', 'EUR', ['counterparty_account' => 'BA39 1610 0000 0000 1001', 'description' => 'RN T-5', 'kind' => 'external']);

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame(1, $r['auto_matched']);
        $this->assertSame('0.5000', OpenAmount::of($invoice->fresh()), 'razlika ostaje otvorena, ne izmišlja se');
    }

    public function test_internal_transfers_fees_and_ignored_are_skipped(): void
    {
        $this->receivable('X-1', '100.00');
        $this->transaction('100.00', 'EUR', ['kind' => 'internal_transfer', 'description' => 'RN X-1']);
        $this->transaction('-3.00', 'EUR', ['kind' => 'fee']);
        $ignored = $this->transaction('100.00', 'EUR', ['kind' => 'external', 'description' => 'RN X-1', 'counterparty_account' => 'BA39 1610 0000 0000 1001']);
        app(PaymentMatcher::class)->ignore($ignored, $this->milos, 'nije uplata kupca');

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame(0, $r['auto_matched']);
        $this->assertSame(2, $r['skipped']);
    }

    public function test_payable_outflow_matches_supplier_invoice_by_iban_and_reference(): void
    {
        app(\App\Domain\Partners\PartnerService::class)->verifyBankAccount(app(\App\Domain\Partners\PartnerService::class)->registerBankAccount($this->supplier, 'SI56 0000 0000 0000 123', $this->ena, ['currency' => 'EUR']), $this->milos, 'test');
        $service = app(InvoiceService::class);
        $invoice = $service->create($this->invoiceData(['number' => 'INV-2026-0041', 'gross_amount' => '2500.00']), $this->ena);
        $service->verify($invoice, $this->ena);
        $service->submitForApproval($invoice, $this->ena);
        $service->approve($invoice, $this->milos);
        $this->transaction('-2500.00', 'EUR', ['counterparty_account' => 'SI56 0000 0000 0000 123', 'description' => 'Placanje INV-2026-0041', 'kind' => 'external']);

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame(1, $r['auto_matched']);
        $this->assertSame('paid', $invoice->fresh()->status);
    }
}
