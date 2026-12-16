<?php

namespace Tests\Feature\Inventory;

use App\Domain\Controls\ControlsService;
use App\Domain\Inventory\InventoryImport;
use App\Domain\Inventory\Quantity;
use App\Domain\Inventory\StockCommitments;
use App\Domain\Inventory\StockPosition;
use App\Domain\Invoices\AllocationService;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\OrderLinking;
use App\Domain\Purchasing\OrderLines;
use App\Models\AuditLog;
use App\Models\GoodsReceipt;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\StockImport;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Codex 5: fizičko, rezervisano, raspoloživo, u dolasku i avansirano bez dupliranja; nepoznato nije nula. */
class StockCommitmentsTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private const FIXTURES = __DIR__.'/../../Fixtures/inventory/';

    private Carbon $today;

    private Item $bts;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('documents.disk'));
        $this->today = Carbon::parse('2026-12-16');
        Carbon::setTestNow('2026-12-16 10:00:00');
        $this->setUpInvoiceWorld();
        $this->importCsv(file_get_contents(self::FIXTURES.'komoran_kretanja.csv'), 'movements');
        app(InventoryImport::class)->confirmAlias(ItemAlias::where('external_code', 'BTS-001')->first(), null, $this->milos);
        $this->bts = Item::where('sku', 'BTS-001')->firstOrFail();
    }

    private function importCsv(string $content, string $profile, string $source = 'komoran'): StockImport
    {
        $tmp = tempnam(sys_get_temp_dir(), 'zal').'.csv';
        file_put_contents($tmp, $content);
        $r = app(InventoryImport::class)->import($tmp, $this->org, $source, $profile, $this->milos, 'test.csv');
        unlink($tmp);

        return $r;
    }

    private function row(array $filters = []): array
    {
        return app(StockPosition::class)->build($this->org, $this->today, null, $filters)['items']->first(fn ($r) => $r['item']->id === $this->bts->id);
    }

    private function order(array $over = []): PurchaseOrder
    {
        return PurchaseOrder::create(array_merge(['organization_id' => $this->org->id, 'partner_id' => $this->supplier->id, 'number' => 'PO-1', 'ordered_on' => '2026-11-01', 'expected_on' => '2027-01-20',
            'currency' => 'EUR', 'total_amount' => '1000.00', 'status' => 'open', 'brand' => 'BTS'], $over));
    }

    private function paidInvoice(PurchaseOrder $order, string $gross, string $paid, array $over = []): \App\Models\Invoice
    {
        $service = app(InvoiceService::class);
        $invoice = $service->create($this->invoiceData(['gross_amount' => $gross] + $over), $this->ena);
        $invoice = $service->approve($service->submitForApproval($service->verify($invoice, $this->ena), $this->ena), $this->milos, 'test');
        app(OrderLinking::class)->linkInvoiceToOrder($invoice, $order);
        app(AllocationService::class)->allocatePayment($invoice, $this->transaction('-'.$paid), $paid, $this->milos);

        return $invoice;
    }

    public function test_without_customer_orders_reserved_and_available_are_unknown_not_zero(): void
    {
        $row = $this->row();

        $this->assertSame('60.000', $row['quantity']);
        $this->assertNull($row['reserved']);
        $this->assertNull($row['available']);
        $this->assertSame('0.000', $row['incoming'], 'nema otvorenih narudžbi dobavljaču, dolazak je stvarno nula');
        $this->actingAs($this->milos)->get('/zalihe')->assertOk()->assertSee('narudžbe kupaca još nisu uvezene');
    }

    public function test_reservations_subtract_shipped_and_already_sold_goods_once(): void
    {
        $file = file_get_contents(self::FIXTURES.'narudzbe_kupaca.csv');
        $r = $this->importCsv($file, 'orders');
        $this->assertSame(7, $r->imported, 'dva reda iste šifre na WEB-1 su jedna stavka');
        $this->assertSame(1, $r->skipped, 'red bez broja narudžbe');
        $this->assertSame(1, $r->unmapped);

        // WEB-1: 7; WEB-2: 4 − 1 = 3; WEB-3 i WEB-4 zatvorene; WEB-5 nepoznat status: 1; R-200: 85 − 80 već prodatih = 5
        $row = $this->row();
        $this->assertSame('16.000', $row['reserved']);
        $this->assertSame('44.000', $row['available']);
        $this->assertSame('60.000', $row['quantity'], 'rezervacija ne mijenja fizičko stanje');
        $info = app(StockCommitments::class)->build($this->org)['reserved_info'];
        $this->assertSame([5, 1, 1], [$info['open_orders'], $info['unknown_status'], $info['unmapped_lines']]);

        $this->assertSame('duplicate', $this->importCsv($file, 'orders')->status);
        $this->assertSame('16.000', $this->row()['reserved']);
        $this->assertNull($this->row(['location_id' => \App\Models\StockLocation::first()->id])['reserved'], 'rezervacija nema lokaciju');
    }

    public function test_newer_file_replaces_order_state_and_older_content_can_return(): void
    {
        $open = "broj narudzbe;sifra;kolicina;status\nWEB-1;BTS-001;5;nova\nWEB-1;VES-77;2;nova\n";
        $this->importCsv($open, 'orders');
        $this->assertSame('5.000', $this->row()['reserved']);

        $this->importCsv("broj narudzbe;sifra;kolicina;status\nWEB-1;BTS-001;3;nova\n", 'orders');
        $this->assertSame('3.000', $this->row()['reserved']);
        $this->assertSame(1, SalesOrder::count());
        $this->assertSame(2, SalesOrderLine::count(), 'uklonjena stavka ostaje zapisana s nulom');
        $this->assertSame('0.000', SalesOrderLine::whereHas('alias', fn ($q) => $q->where('external_code', 'VES-77'))->first()->quantity);

        $this->assertSame('done', $this->importCsv($open, 'orders')->status, 'povratak na raniji sadržaj je promjena, ne duplikat');
        $this->assertSame('5.000', $this->row()['reserved']);

        $this->importCsv("broj narudzbe;sifra;kolicina;status\nWEB-1;BTS-001;5;isporuceno\n", 'orders');
        $this->assertSame('0.000', $this->row()['reserved']);
    }

    public function test_orders_file_needs_order_number(): void
    {
        $this->actingAs($this->milos)->post('/zalihe/uvoz', ['source' => 'web', 'profile' => 'orders', 'file' => UploadedFile::fake()->createWithContent('n.csv', "sifra;kolicina\nBTS-001;5\n")])
            ->assertRedirect()->assertSessionHas('error');
        $this->assertSame(0, SalesOrder::count());
        $this->assertNull($this->row()['reserved'], 'neuspio uvoz nije izvor');
    }

    public function test_browser_upload_without_extension_is_read(): void
    {
        $this->actingAs($this->milos)->post('/zalihe/uvoz', ['source' => 'web', 'profile' => 'orders', 'file' => UploadedFile::fake()->createWithContent('n.csv', "broj narudzbe;sifra;kolicina\nWEB-1;BTS-001;5\n")])
            ->assertRedirect()->assertSessionHas('status');
        $this->assertSame(1, SalesOrder::count());
    }

    public function test_incoming_and_prepaid_follow_lines_and_receipts(): void
    {
        $order = $this->order();
        $this->assertNull($this->row()['incoming'], 'narudžba istog brenda bez stavki: dolazak nepoznat');

        $lines = app(OrderLines::class);
        $a = $lines->add($order, $this->bts, '', '', '60', '10.00', $this->ena);
        $b = $lines->add($order, null, 'DOB-9', 'Model nepoznat', '40', '10.00', $this->ena);
        $this->assertSame('supplier:'.$this->supplier->id, $b->alias->source);
        $this->paidInvoice($order, '1000.00', '300.00');

        $row = $this->row();
        $this->assertSame('60.000', $row['incoming']);
        $this->assertSame('2027-01-20', $row['expected_on']->toDateString());
        $this->assertSame('180.0000', $row['prepaid']['EUR'], '300 × 600 / 1000');
        $this->assertSame('60.000', $row['quantity'], 'dolazak se ne dodaje na fizičko');
        $this->assertSame(1, app(StockCommitments::class)->build($this->org)['unmapped_order_lines']);

        // Prijem 20 kom stavke A (200 EUR): ostaje 40 u dolasku; plaćeno 300 − primljeno 200 = 100, A nosi 400/800
        $this->actingAs($this->milos)->post("/nabavka/narudzba/{$order->id}/prijem", ['number' => 'PR-1', 'received_on' => '2026-12-16', 'quantities' => [$a->id => '20', $b->id => '']])->assertRedirect()->assertSessionHas('status');
        $this->assertSame('partially_received', $order->fresh()->status);
        $this->assertSame('200.0000', GoodsReceipt::first()->total_amount);
        $row = $this->row();
        $this->assertSame('40.000', $row['incoming']);
        $this->assertSame('50.0000', $row['prepaid']['EUR']);

        $this->actingAs($this->milos)->post("/nabavka/narudzba/{$order->id}/prijem", ['number' => 'PR-2', 'received_on' => '2026-12-16', 'quantities' => [$a->id => '40', $b->id => '40']])->assertRedirect();
        $this->assertSame('received', $order->fresh()->status);
        $this->assertSame('0.000', $this->row()['incoming']);
        $this->assertSame([], $this->row()['prepaid']);
    }

    public function test_prepaid_is_unknown_without_price_and_never_converted(): void
    {
        $order = $this->order();
        app(OrderLines::class)->add($order, $this->bts, '', '', '10', null, $this->ena);
        $this->paidInvoice($order, '1000.00', '300.00');
        $this->assertNull($this->row()['prepaid']['EUR']);
        $this->assertSame('300.0000', app(StockCommitments::class)->prepaid($order->fresh()));

        $usd = $this->order(['number' => 'PO-2', 'currency' => 'USD']);
        $this->paidInvoice($usd, '500.00', '100.00', ['number' => 'INV-2']);
        $this->assertNull(app(StockCommitments::class)->prepaid($usd->fresh()));
    }

    public function test_partly_linked_invoice_counts_only_its_share(): void
    {
        $order = $this->order();
        $invoice = $this->paidInvoice($order, '1000.00', '500.00');
        $invoice->orderLinks()->update(['amount' => '400.00']);
        $this->assertSame('200.0000', app(StockCommitments::class)->prepaid($order->fresh()));
    }

    public function test_advance_applied_to_final_invoice_is_counted_exactly_once(): void
    {
        $order = $this->order();
        $proforma = $this->paidInvoice($order, '1000.00', '300.00', ['type' => 'proforma', 'number' => 'PRO-1']);
        $service = app(InvoiceService::class);
        $final = $service->create($this->invoiceData(['type' => 'final', 'number' => 'F-1', 'related_invoice_id' => $proforma->id]), $this->ena);
        $final = $service->approve($service->submitForApproval($service->verify($final, $this->ena), $this->ena), $this->milos, 'test');
        app(AllocationService::class)->applyRelatedAdvances($final, $this->milos);
        app(OrderLinking::class)->linkInvoiceToOrder($final, $order);
        $this->assertSame('300.0000', app(StockCommitments::class)->prepaid($order->fresh()), 'vezani i predračun i konačna');

        $proforma->orderLinks()->delete();
        $this->assertSame('300.0000', app(StockCommitments::class)->prepaid($order->fresh()), 'vezana samo konačna');
    }

    public function test_lines_file_is_idempotent_and_goes_through_mapping(): void
    {
        $order = $this->order();
        $csv = "sifra;naziv;kolicina;cijena\nDOB-1;Model A;12;5,50\nDOB-2;Model B;8;\n;bez sifre;3;\n";
        foreach ([1, 2] as $i) {
            $this->actingAs($this->milos)->post("/nabavka/narudzba/{$order->id}/stavke", ['file' => UploadedFile::fake()->createWithContent('stavke.csv', $csv)])->assertRedirect()->assertSessionHas('status');
        }
        $this->assertSame(2, PurchaseOrderLine::count());
        $this->assertSame('5.5000', PurchaseOrderLine::first()->unit_price);
        $this->assertNull(PurchaseOrderLine::where('code', 'DOB-2')->first()->unit_price, 'cijena nepoznata, ne nula');
        $this->assertSame('0.000', $this->row()['incoming']);

        app(InventoryImport::class)->confirmAlias(ItemAlias::where('external_code', 'DOB-1')->first(), $this->bts, $this->milos);
        $this->assertSame('12.000', $this->row()['incoming'], 'potvrda šifre uvodi robu u dolazak');
    }

    public function test_quantity_correction_keeps_history_and_respects_received(): void
    {
        $order = $this->order();
        $line = app(OrderLines::class)->add($order, $this->bts, '', '', '10', '5', $this->ena);
        app(OrderLinking::class)->recordLineReceipt($order, ['number' => 'PR-1'], [$line->id => '6']);

        $this->actingAs($this->milos)->post("/nabavka/stavka/{$line->id}/kolicina", ['quantity' => '5', 'reason' => 'greška'])->assertSessionHas('error');
        $this->actingAs($this->milos)->post("/nabavka/stavka/{$line->id}/kolicina", ['quantity' => '6', 'reason' => 'ostatak otkazan'])->assertSessionHas('status');
        $this->assertSame('received', $order->fresh()->status);
        $log = AuditLog::where('action', 'purchase.order_line.quantity')->firstOrFail();
        $this->assertStringContainsString('10', json_encode($log->getAttributes()));
    }

    public function test_receipt_of_order_with_lines_requires_quantities_and_own_lines(): void
    {
        $order = $this->order();
        app(OrderLines::class)->add($order, $this->bts, '', '', '10', '5', $this->ena);
        $foreign = app(OrderLines::class)->add($this->order(['number' => 'PO-2']), $this->bts, '', '', '10', '5', $this->ena);

        $base = ['number' => 'PR-1', 'received_on' => '2026-12-16', 'total_amount' => '50'];
        $this->actingAs($this->milos)->post("/nabavka/narudzba/{$order->id}/prijem", $base)->assertSessionHasErrors('quantities');
        $this->actingAs($this->milos)->post("/nabavka/narudzba/{$order->id}/prijem", $base + ['quantities' => [$foreign->id => '3']])->assertSessionHas('error');
        $this->assertSame(0, GoodsReceipt::count());
    }

    public function test_permissions_hide_prepaid_and_block_line_entry(): void
    {
        $order = $this->order();
        $line = app(OrderLines::class)->add($order, $this->bts, '', '', '10', '5', $this->ena);
        foreach (["/nabavka/narudzba/{$order->id}/stavka", "/nabavka/narudzba/{$order->id}/stavke", "/nabavka/stavka/{$line->id}/kolicina"] as $url) {
            $this->actingAs($this->marketing)->post($url, ['quantity' => '1', 'code' => 'X', 'reason' => 'x'])->assertForbidden();
        }
        $this->actingAs($this->marketing)->get('/zalihe')->assertOk()->assertDontSee('Avansirano')->assertDontSee('PO-1');
        $this->assertStringNotContainsString('Avansirano', $this->actingAs($this->marketing)->get('/zalihe?export=csv')->streamedContent());
        $csv = $this->actingAs($this->milos)->get('/zalihe?export=csv')->streamedContent();
        $this->assertStringContainsString('Avansirano', $csv);
        $this->assertStringContainsString('nepoznato', $csv, 'rezervisano bez izvora u izvozu nije prazno ni nula');

        $other = \App\Models\Organization::create(['name' => 'Druga', 'tax_id' => '1']);
        $order->forceFill(['organization_id' => $other->id])->save();
        $this->actingAs($this->milos)->post("/nabavka/stavka/{$line->id}/kolicina", ['quantity' => '1', 'reason' => 'x'])->assertNotFound();
    }

    public function test_screens_and_controls_report_oversold_stale_and_overdue(): void
    {
        $this->importCsv("broj narudzbe;sifra;kolicina;status\nWEB-1;BTS-001;70;nova\nWEB-2;BTS-001;1;cudno\n", 'orders');
        $order = $this->order(['expected_on' => '2026-12-01']);
        $this->order(['number' => 'PO-2', 'brand' => 'Vesna']);
        app(OrderLines::class)->add($order, $this->bts, '', '', '1000', '5', $this->ena);
        $this->assertSame('-11.000', $this->row()['available']);

        $this->actingAs($this->milos)->get('/zalihe')->assertOk()->assertSee('-11')->assertSee('1.000')->assertSee('PO-2');
        $this->actingAs($this->milos)->get('/nabavka')->assertOk()->assertSee('BTS-001')->assertSee('roba u dolasku po artiklu nije poznata');

        $codes = fn (Carbon $day) => collect(app(ControlsService::class)->collect($this->org, $day))->flatten()->map(fn ($c) => $c->code ?? null)->filter()->unique()->all();
        $now = $codes($this->today);
        foreach (['inventory_oversold', 'reservation_unknown_status', 'purchase_order_overdue', 'purchase_order_without_lines'] as $code) {
            $this->assertContains($code, $now);
        }
        $this->assertNotContains('reservation_stale', $now);
        $this->assertContains('reservation_stale', $codes($this->today->copy()->addDays(5)));
    }

    public function test_quantity_format_has_no_float_rounding(): void
    {
        $this->assertSame('1.234,5', Quantity::format('1234.500'));
        $this->assertSame('-11', Quantity::format('-11.000'));
        $this->assertSame('0', Quantity::format('0.000'));
        $this->assertSame('nepoznato', Quantity::format(null));
        $this->assertSame('123.456.789.012.345,678', Quantity::format('123456789012345.678'));
    }
}
