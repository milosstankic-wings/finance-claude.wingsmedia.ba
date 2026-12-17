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
        $this->travelTo('2026-12-15 10:00:00'); // brojevi faktura nose godinu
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

    /** Kako kupci stvarno pišu broj fakture na uplatnici. */
    public function test_number_written_compact_glued_or_shortened_is_recognized(): void
    {
        foreach ([['26-3000-001511', '263000001511'], ['26-3000-001379', 'RN26-3000-001379'], ['26-3000-001618', 'RN BR001618']] as $k => [$number, $text]) {
            $invoice = $this->receivable($number, '10'.$k.'.00');
            $this->transaction('10'.$k.'.00', 'EUR', ['counterparty_name' => 'APOTEKA ZDRAVLJE DOO TUZLA', 'description' => $text, 'kind' => 'external']);

            $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

            $this->assertSame(1, $r['auto_matched'], $text);
            $this->assertSame('paid', $invoice->fresh()->status, $text);
        }
    }

    public function test_one_payment_covers_several_named_invoices_only_when_sum_is_equal(): void
    {
        $a = $this->receivable('26-3000-001208', '100.00');
        $b = $this->receivable('26-3000-001209', '50.00');
        $tx = $this->transaction('150.00', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o.', 'description' => 'RN. 1208,1209', 'kind' => 'external']);
        $c = $this->receivable('26-3000-001300', '70.00');
        $d = $this->receivable('26-3000-001301', '80.00');
        $this->transaction('149.00', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o.', 'description' => 'RN. 1300,1301', 'kind' => 'external']);

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame(1, $r['auto_matched']);
        $this->assertSame(1, $r['suggested']);
        $this->assertSame(['paid', 'paid'], [$a->fresh()->status, $b->fresh()->status]);
        $this->assertSame(PaymentMatcher::STATUS_MATCHED, $tx->fresh()->match_status);
        $this->assertSame(['70.0000', '80.0000'], [OpenAmount::of($c->fresh()), OpenAmount::of($d->fresh())]);
    }

    public function test_full_number_with_partial_name_matches_but_unrelated_payer_is_only_suggested(): void
    {
        $hospital = $this->partner('JU KB "Dr. Safet Primjer"', 'BA222', 'EUR', ['is_customer' => true]);
        $a = $this->receivable('26-3000-001634', '300.00', $hospital);
        $b = $this->receivable('26-3000-001635', '400.00', $hospital);
        $this->transaction('300.00', 'EUR', ['counterparty_name' => 'JU KANTONALNA BOLNICA DR.SAFET PRIMJER MOSTAR', 'description' => 'RN 26-3000-001634', 'kind' => 'external']);
        $this->transaction('400.00', 'EUR', ['counterparty_name' => 'Neko Drugi', 'description' => 'RN 26-3000-001635', 'kind' => 'external']);

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame([1, 1], [$r['auto_matched'], $r['suggested']]);
        $this->assertSame('paid', $a->fresh()->status);
        $this->assertSame('400.0000', OpenAmount::of($b->fresh()));
    }

    public function test_last_years_number_and_courier_transfer_do_not_suggest_unrelated_invoices(): void
    {
        $this->receivable('26-3000-001316', '60.00');
        $old = $this->transaction('60.00', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o.', 'description' => 'RN 25 3000 001316', 'kind' => 'external', 'booked_on' => '2026-12-01']);
        $bulk = $this->transaction('20000.00', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o.', 'description' => 'PRENOS SREDSTAVA', 'kind' => 'external', 'booked_on' => '2026-12-01']);
        $matcher = app(PaymentMatcher::class);

        $this->assertCount(0, $matcher->suggest($old));
        $this->assertCount(0, $matcher->suggest($bulk));
    }

    public function test_short_number_never_matches_invoice_issued_after_payment(): void
    {
        $this->receivable('26-3000-001208', '90.00');
        $tx = $this->transaction('100.00', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o.', 'description' => 'RN 1208', 'kind' => 'external', 'booked_on' => now()->subMonths(6)->toDateString()]);

        $this->assertCount(0, app(PaymentMatcher::class)->suggest($tx->fresh()));
    }

    public function test_payer_account_is_learned_from_confirmed_match_and_forgotten_when_reversed(): void
    {
        $partner = $this->partner('Lanac Primjer', 'BA333', 'EUR', ['is_customer' => true]);
        $invoice = $this->receivable('26-3000-000700', '10.00', $partner);
        $first = $this->transaction('10.00', 'EUR', ['counterparty_name' => 'SASVIM DRUGO IME', 'counterparty_account' => '1610000000007777', 'description' => 'uplata', 'kind' => 'external']);
        $second = $this->transaction('20.00', 'EUR', ['counterparty_name' => 'SASVIM DRUGO IME', 'counterparty_account' => '1610000000007777', 'description' => 'uplata', 'kind' => 'external']);
        $matcher = app(PaymentMatcher::class);
        $this->assertNull($matcher->identifyPartner($second));

        $allocation = $matcher->apply($first, $invoice, '10.00', $this->milos);
        $this->assertSame($partner->id, $matcher->identifyPartner($second)?->id);

        app(\App\Domain\Invoices\AllocationService::class)->reverse($allocation, $this->milos, 'pogrešno');
        $this->assertNull(app(PaymentMatcher::class)->identifyPartner($second));
    }

    public function test_glued_numbers_are_split_only_when_sum_equals_payment(): void
    {
        $a = $this->receivable('26-3000-000096', '100.00');
        $b = $this->receivable('26-3000-000118', '50.00');
        $c = $this->receivable('26-3000-000120', '25.00');
        $this->transaction('175.00', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o.', 'description' => 'UPLATA PO RN 263000000096118120', 'kind' => 'external', 'booked_on' => '2026-12-31']);
        $d = $this->receivable('26-3000-000130', '10.00');
        $e = $this->receivable('26-3000-000131', '20.00');
        $this->transaction('29.00', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o.', 'description' => 'UPLATA PO RN 263000000130131', 'kind' => 'external', 'booked_on' => '2026-12-31']);

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame(1, $r['auto_matched']);
        $this->assertSame(['paid', 'paid', 'paid'], [$a->fresh()->status, $b->fresh()->status, $c->fresh()->status]);
        $this->assertSame(['10.0000', '20.0000'], [OpenAmount::of($d->fresh()), OpenAmount::of($e->fresh())]);
    }

    /** Kupac plati po predračunu prije fakture; PANTHEON kasnije javi koji je predračun prešao u fakturu. */
    public function test_payment_by_proforma_number_matches_invoice_created_from_it(): void
    {
        $invoice = $this->receivable('26-3000-001634', '300.00');
        $other = $this->receivable('26-3000-001635', '300.00');
        $tx = $this->transaction('300.00', 'EUR', ['counterparty_name' => 'Apoteka Zdravlje d.o.o.', 'description' => 'predračun26-0101-000562', 'kind' => 'external', 'booked_on' => now()->subDays(5)->toDateString()]);
        $matcher = app(PaymentMatcher::class);
        $this->assertSame(0, $matcher->run($this->org, $this->milos)['auto_matched'], 'bez veze s predračunom nema automatskog knjiženja');

        $invoice->forceFill(['order_reference' => '26-0101-000561, 26-0101-000562'])->save();
        $this->assertSame(1, $matcher->run($this->org, $this->milos)['auto_matched']);

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('300.0000', OpenAmount::of($other->fresh()));
        $this->assertSame(PaymentMatcher::STATUS_MATCHED, $tx->fresh()->match_status);
    }

    public function test_account_learned_from_later_payment_resolves_earlier_one_in_same_run(): void
    {
        // Dva partnera s istim početkom naziva: sam naziv „Lanac Primjer“ nije dovoljan.
        $chain = $this->partner('Lanac Primjer Sarajevo', 'BA444', 'EUR', ['is_customer' => true]);
        $this->partner('Lanac Primjer Tuzla', 'BA445', 'EUR', ['is_customer' => true]);
        $first = $this->receivable('26-3000-000801', '11.00', $chain);
        $second = $this->receivable('26-3000-000802', '12.00', $chain);
        $common = ['counterparty_name' => 'LANAC PRIMJER', 'counterparty_account' => '1610000000008888', 'kind' => 'external'];
        $this->transaction('11.00', 'EUR', $common + ['description' => 'RN 801']);
        $this->transaction('12.00', 'EUR', $common + ['description' => 'RN 26-3000-000802']);

        $r = app(PaymentMatcher::class)->run($this->org, $this->milos);

        $this->assertSame(2, $r['auto_matched']);
        $this->assertSame(['paid', 'paid'], [$first->fresh()->status, $second->fresh()->status]);
    }
}
