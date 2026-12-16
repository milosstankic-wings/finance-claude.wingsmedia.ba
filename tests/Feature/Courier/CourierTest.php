<?php

namespace Tests\Feature\Courier;

use App\Domain\Controls\ControlsService;
use App\Domain\Courier\CourierService;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Treasury\PlanEventSync;
use App\Models\Allocation;
use App\Models\CourierSettlement;
use App\Models\CourierShipment;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\PlanEvent;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** X Express: pošiljka, otkup, dostava, povrat, provizija, obračun i uplata kao jedan lanac (codex 5). */
class CourierTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private Carbon $today;

    private Invoice $inv1;

    private Invoice $inv2;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('courier.enabled', true); // modul je podrazumijevano isključen
        Storage::fake(config('documents.disk'));
        $this->setUpInvoiceWorld();
        $this->today = Carbon::parse('2026-12-16');
        $k1 = $this->partner('Kupac Jedan', '4400000000011');
        $k2 = $this->partner('Kupac Dva', '4400000000022');
        $this->inv1 = Invoice::create($this->invoiceData(['partner_id' => $k1->id, 'direction' => 'receivable', 'number' => 'IF-2026-501', 'normalized_number' => \App\Domain\Invoices\InvoiceNumber::normalize('IF-2026-501'), 'fiscal_year' => 2026, 'currency' => 'BAM', 'gross_amount' => '117.00', 'status' => 'approved', 'issue_date' => '2026-11-30', 'due_date' => '2026-12-30']));
        $this->inv2 = Invoice::create($this->invoiceData(['partner_id' => $k2->id, 'direction' => 'receivable', 'number' => 'IF-2026-502', 'normalized_number' => \App\Domain\Invoices\InvoiceNumber::normalize('IF-2026-502'), 'fiscal_year' => 2026, 'currency' => 'BAM', 'gross_amount' => '58.50', 'status' => 'approved', 'order_reference' => 'WEB-7781', 'issue_date' => '2026-11-30', 'due_date' => '2026-12-30']));
    }

    private function importShipments(): \App\Models\CourierImport
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xe').'.csv';
        copy(__DIR__.'/../../Fixtures/courier/xexpress_posiljke.csv', $tmp);
        $r = app(CourierService::class)->importShipments($tmp, $this->org, 'xexpress', $this->milos, 'posiljke.csv');
        unlink($tmp);

        return $r;
    }

    private function importSettlement(?string $declared = null): \App\Models\CourierImport
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xe').'.csv';
        copy(__DIR__.'/../../Fixtures/courier/xexpress_obracun.csv', $tmp);
        $r = app(CourierService::class)->importSettlement($tmp, $this->org, 'xexpress', 'OBR-48', Carbon::parse('2026-12-10'), $declared, $this->milos, 'obracun.csv');
        unlink($tmp);

        return $r;
    }

    public function test_shipments_match_invoices_by_number_or_order_reference_and_import_is_idempotent(): void
    {
        $r = $this->importShipments();
        $this->assertSame(4, $r->imported);
        $this->assertSame(2, $r->unmatched, 'vraćena bez reference i nepoznata referenca');

        $s1 = CourierShipment::where('shipment_number', 'XE1001')->first();
        $this->assertSame($this->inv1->id, $s1->invoice_id, 'po broju fakture');
        $this->assertSame('delivered', $s1->status);
        $s2 = CourierShipment::where('shipment_number', 'XE1002')->first();
        $this->assertSame($this->inv2->id, $s2->invoice_id, 'po broju narudžbe');
        $this->assertSame('returned', CourierShipment::where('shipment_number', 'XE1003')->value('status'));
        $s4 = CourierShipment::where('shipment_number', 'XE1004')->first();
        $this->assertNull($s4->invoice_id);
        $this->assertSame('shipped', $s4->status);

        $again = $this->importShipments();
        $this->assertSame('duplicate', $again->status);
        $this->assertSame(4, CourierShipment::count());
    }

    public function test_delivered_shipment_replaces_invoice_in_plan_until_settlement(): void
    {
        $this->importShipments();
        app(PlanEventSync::class)->sync($this->org, $this->today);

        $viaCourier = PlanEvent::where('source_type', CourierShipment::class)->get();
        $this->assertCount(3, $viaCourier, 'isporučene dvije i jedna u dostavi; vraćena ne');
        $e1 = $viaCourier->first(fn ($e) => str_contains($e->title, 'XE1001'));
        $this->assertSame('courier', $e1->kind);
        $this->assertSame('117.0000', $e1->amount, 'provizija nepoznata: bruto otkup');
        $this->assertSame('expected', $e1->certainty);
        $this->assertSame('2026-12-16', $e1->expected_on->toDateString(), 'isporučeno 3.12. + 7 + 3 = 13.12. je prošlo, pa danas');
        $this->assertStringContainsString('nepoznata', $e1->note);
        $e4 = $viaCourier->first(fn ($e) => str_contains($e->title, 'XE1004'));
        $this->assertSame('estimated', $e4->certainty);
        $this->assertTrue((bool) $e4->is_probable);

        $invoiceEvent = PlanEvent::where('source_type', Invoice::class)->where('source_id', $this->inv1->id)->first();
        $this->assertNull($invoiceEvent, 'faktura vezana za pošiljku ne ulazi u plan posebno');
    }

    public function test_settlement_closes_customer_invoices_by_cod_and_opens_receivable_from_courier(): void
    {
        $this->importShipments();
        app(PlanEventSync::class)->sync($this->org, $this->today);
        $r = $this->importSettlement('170.50');
        $this->assertSame(1, $r->imported, 'XE1005 nije bila u izvozu pošiljki');

        $st = CourierSettlement::where('number', 'OBR-48')->first();
        $this->assertSame('207.0000', $st->collected_amount);
        $this->assertSame('9.5000', $st->commission_amount);
        $this->assertSame('197.5000', $st->net_amount);
        $this->assertSame('discrepancy', $st->status, 'neto iz dokumenta 170,50 ≠ 197,50');
        $this->assertStringContainsString('XE1002', $st->note, 'otkup 58,50 ≠ 60,00 u napomeni');
        $this->assertStringContainsString('Neto po dokumentu', $st->note);

        $this->assertSame('0.0000', OpenAmount::of($this->inv1->fresh()), 'otkup zatvara fakturu kupca');
        $cash = Allocation::where('invoice_id', $this->inv1->id)->first();
        $this->assertSame('cash', $cash->type);
        $this->assertStringContainsString('OBR-48', $cash->note);
        $this->assertSame('0.0000', OpenAmount::of($this->inv2->fresh()), 'najviše otvoreni iznos; višak ostaje zabilježen');
        $s2 = CourierShipment::where('shipment_number', 'XE1002')->first();
        $this->assertStringContainsString('Otkup po pošiljci', $s2->discrepancy);

        $courier = Partner::where('organization_id', $this->org->id)->where('name', 'X Express')->first();
        $this->assertNotNull($courier);
        $this->assertSame($courier->id, $st->invoice->partner_id);
        $this->assertSame('197.5000', $st->invoice->gross_amount);
        $this->assertSame('receivable', $st->invoice->direction);
        $this->assertSame('2026-12-13', $st->invoice->due_date->toDateString());

        app(PlanEventSync::class)->sync($this->org, $this->today);
        $this->assertSame('cancelled', PlanEvent::where('source_type', CourierShipment::class)->where('source_id', CourierShipment::where('shipment_number', 'XE1001')->value('id'))->value('status'));
        $this->assertNotNull(PlanEvent::where('source_type', Invoice::class)->where('source_id', $st->invoice_id)->whereIn('status', ['planned', 'overdue'])->first(), 'potraživanje od kurira je u planu');

        $dup = $this->importSettlement();
        $this->assertSame('duplicate', $dup->status);
    }

    public function test_courier_payment_closes_settlement_and_controls_show_unremitted(): void
    {
        $this->importShipments();
        $this->importSettlement();
        $tx = $this->transaction('197.50', 'BAM', ['booked_on' => '2026-12-12', 'counterparty_name' => 'X EXPRESS DOO', 'description' => 'Isplata po obračunu OBR-48', 'match_status' => 'unmatched']);
        $n = app(CourierService::class)->matchPayments($this->org, $this->milos);
        $this->assertSame(1, $n);
        $st = CourierSettlement::where('number', 'OBR-48')->first();
        $this->assertSame('paid', $st->status);
        $this->assertSame($tx->id, $st->transaction_id);
        $this->assertSame('0.0000', OpenAmount::of($st->invoice->fresh()));

        // Kontrola: pošiljka isporučena, a bez obračuna duže od 14 dana
        CourierShipment::create(['organization_id' => $this->org->id, 'courier' => 'xexpress', 'shipment_number' => 'XE0900', 'cod_amount' => '75.00', 'status' => 'delivered', 'delivered_on' => '2026-11-20']);
        $codes = collect(app(ControlsService::class)->collect($this->org, $this->today)['items'])->pluck('code');
        $this->assertContains('courier_unremitted', $codes);
        $this->assertContains('courier_unmatched', $codes);

        $this->actingAs($this->milos)->get('/kuriri')->assertOk()->assertSee('OBR-48')->assertSee('nedoznačeno');
        $this->actingAs($this->marko)->get('/kuriri')->assertOk();
        $this->actingAs($this->marko)->post('/kuriri/uplate')->assertForbidden();
        $this->actingAs($this->marketing)->get('/kuriri')->assertForbidden();
    }

    public function test_manual_link_books_cod_from_existing_settlement(): void
    {
        $this->importShipments();
        $this->importSettlement();
        $k5 = $this->partner('Kupac Pet', '4400000000055');
        $inv5 = Invoice::create($this->invoiceData(['partner_id' => $k5->id, 'direction' => 'receivable', 'number' => 'IF-2026-505', 'normalized_number' => \App\Domain\Invoices\InvoiceNumber::normalize('IF-2026-505'), 'fiscal_year' => 2026, 'currency' => 'BAM', 'gross_amount' => '30.00', 'status' => 'approved']));
        $s5 = CourierShipment::where('shipment_number', 'XE1005')->first();
        $this->assertNull($s5->invoice_id);

        $this->actingAs($this->milos)->post('/kuriri/posiljka/'.$s5->id, ['action' => 'link', 'invoice_number' => 'IF-2026-505'])->assertRedirect();
        $this->assertSame('0.0000', OpenAmount::of($inv5->fresh()));
        $this->assertTrue((bool) $s5->fresh()->cod_allocated);
    }

    public function test_disabled_module_disappears_and_invoices_return_to_plan(): void
    {
        $this->importShipments();
        $sync = app(\App\Domain\Treasury\PlanEventSync::class);
        $sync->sync($this->org, $this->today);
        $active = fn (string $type) => \App\Models\PlanEvent::where('source_type', $type)->whereNotIn('status', ['cancelled', 'realized'])->count();
        $this->assertGreaterThan(0, $active(\App\Models\CourierShipment::class));
        $this->assertSame(0, $active(Invoice::class));

        config()->set('courier.enabled', false);
        $sync->sync($this->org, $this->today);
        $this->assertSame(0, $active(\App\Models\CourierShipment::class));
        $this->assertSame(2, $active(Invoice::class), 'fakture kupaca su opet u planu, svaka jednom');
        $this->assertGreaterThan(0, \App\Models\CourierShipment::count(), 'podaci se ne brišu');

        $this->actingAs($this->milos)->get('/kuriri')->assertNotFound();
        $this->actingAs($this->milos)->post('/kuriri/uvoz')->assertNotFound();
        $this->actingAs($this->milos)->get('/kontrole')->assertOk()->assertDontSee('Kuriri')->assertDontSee('Pošiljke bez fakture');
    }
}
