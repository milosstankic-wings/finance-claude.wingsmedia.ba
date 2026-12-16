<?php

namespace Tests\Feature\Inventory;

use App\Domain\Inventory\InventoryImport;
use App\Domain\Inventory\StockPosition;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\StockImport;
use App\Models\StockLot;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Zalihe: uvoz idempotentan, mapiranje uz potvrdu, FIFO serije, transfer ne podmlađuje, starost, mrtva zaliha, nestašica, opseg brendova. */
class InventoryImportTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private string $fixture;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('documents.disk'));
        $this->setUpInvoiceWorld();
        $this->fixture = __DIR__.'/../../Fixtures/inventory/komoran_kretanja.csv';
        $this->today = Carbon::parse('2026-12-16');
    }

    private function import(): StockImport
    {
        $tmp = tempnam(sys_get_temp_dir(), 'zal').'.csv';
        copy($this->fixture, $tmp);
        $r = app(InventoryImport::class)->import($tmp, $this->org, 'komoran', 'movements', $this->milos, 'komoran_kretanja.csv');
        unlink($tmp);

        return $r;
    }

    public function test_import_waits_for_mapping_and_is_idempotent(): void
    {
        $r = $this->import();

        $this->assertSame('done', $r->status);
        $this->assertSame(9, $r->imported, '8 redova, transfer daje 2 kretanja');
        $this->assertSame(9, $r->unmapped, 'bez potvrde ništa ne ulazi u stanje');
        $this->assertSame(0, Item::count());
        $this->assertSame(3, ItemAlias::where('status', 'pending')->count());
        $this->assertSame(0, StockLot::count());

        $again = $this->import();
        $this->assertSame('duplicate', $again->status);
        $this->assertSame(9, StockMovement::count());
    }

    public function test_confirming_mapping_builds_fifo_lots_and_transfer_keeps_age(): void
    {
        $this->import();
        $alias = ItemAlias::where('external_code', 'BTS-001')->first();
        $this->actingAs($this->milos)->post('/zalihe/mapiranje/'.$alias->id, ['action' => 'new', 'brand' => 'BTS'])->assertRedirect();

        $item = Item::where('sku', 'BTS-001')->first();
        $this->assertSame('BTS', $item->brand);
        $this->assertSame('3850000000011', $item->ean);
        $this->assertSame('13.0000', $item->last_cost, 'posljednji prijem');
        $this->assertSame(6, StockMovement::where('item_id', $item->id)->where('applied', true)->count(), '5 redova, transfer su 2 kretanja');

        $data = app(StockPosition::class)->build($this->org, $this->today);
        $row = $data['items']->first(fn ($r) => $r['item']->id === $item->id);
        // Glavni: 100 + 50 − 30 (transfer) − 80 = 40; Poslovnica: 30 − 10 = 20
        $this->assertSame('60.000', $row['quantity']);
        // FIFO: transfer 30 iz serije 1.3. (100 → 70); prodaja 80 u glavnom troši 70 iz 1.3. i 10 iz 15.6. → glavni: 40 iz 15.6.
        // Poslovnica: serija iz 1.3. (30 → 20 poslije prodaje 10). Starost na 16.12.2026: 1.3. = 290 dana (181–365), 15.6. = 184 dana (181–365)
        $this->assertSame('60.000', $row['age']['d181_365']);
        $this->assertSame('2026-03-01', $row['oldest']->toDateString(), 'transfer ne podmlađuje robu');
        $lots = StockLot::where('item_id', $item->id)->where('quantity_left', '>', 0)->get();
        $this->assertTrue($lots->every(fn ($l) => ! $l->estimated), 'prijemi s datumom nisu procjena');
        $shopLot = $lots->first(fn ($l) => $l->location->code === 'poslovnica-brcko');
        $this->assertSame('2026-03-01', $shopLot->received_on->toDateString());
        $this->assertSame('12.5000', $shopLot->unit_cost, 'serija nosi svoju nabavnu');
        // Vrijednost: 40 × 13 + 20 × 12,5 = 770
        $this->assertSame('770.00', $row['value']);
        $this->assertFalse($row['dead']);
    }

    public function test_dead_stock_shortage_and_brand_scope(): void
    {
        $this->import();
        foreach (ItemAlias::whereIn('external_code', ['BTS-001', 'VES-77'])->get() as $a) {
            app(InventoryImport::class)->confirmAlias($a, null, $this->milos);
        }
        $data = app(StockPosition::class)->build($this->org, $this->today);
        $vesna = $data['items']->first(fn ($r) => $r['item']->sku === 'VES-77');
        $this->assertSame('35.000', $vesna['quantity']);
        $this->assertTrue($vesna['dead'], 'posljednja prodaja 15.3.2025, više od 180 dana');
        $this->assertSame('35.000', $vesna['age']['d366_730']);
        $this->assertSame(1, $data['dead']->count());
        $this->assertSame(1, $data['unmapped'], 'NOVO-9 i dalje čeka');

        // Nestašica: prodaja u zadnjih 30 dana, a stanje 0
        $item = Item::where('sku', 'BTS-001')->first();
        $loc = \App\Models\StockLocation::where('code', 'glavni')->first();
        StockMovement::create(['organization_id' => $this->org->id, 'item_id' => $item->id, 'location_id' => $loc->id, 'kind' => 'sale', 'quantity' => '-60', 'moved_on' => '2026-12-10', 'source' => 'test', 'source_ref' => 's1']);
        $data = app(StockPosition::class)->build($this->org, $this->today);
        $bts = $data['items']->first(fn ($r) => $r['item']->sku === 'BTS-001');
        $this->assertSame('0.000', $bts['quantity']);
        $this->assertTrue($bts['shortage']);

        // Marketing bez dodijeljenih brendova ne vidi nijedan artikal; direktor vidi sve
        $this->actingAs($this->marketing)->get('/zalihe')->assertOk()->assertDontSee('BTS-001');
        $this->actingAs($this->milos)->get('/zalihe')->assertOk()->assertSee('BTS-001')->assertSee('mrtva zaliha');
        $this->actingAs($this->marko)->get('/zalihe')->assertForbidden();
    }

    public function test_snapshot_profile_books_difference_as_adjustment(): void
    {
        $this->import();
        app(InventoryImport::class)->confirmAlias(ItemAlias::where('external_code', 'VES-77')->first(), null, $this->milos);
        $tmp = tempnam(sys_get_temp_dir(), 'zal').'.csv';
        file_put_contents($tmp, "sifra;magacin;datum;kolicina\nVES-77;Glavni;2026-12-15;30\n");
        $r = app(InventoryImport::class)->import($tmp, $this->org, 'komoran', 'snapshot', $this->milos, 'stanje.csv');
        unlink($tmp);

        $this->assertSame(1, $r->imported);
        $adj = StockMovement::where('kind', 'adjustment')->first();
        $this->assertSame('-5.000', $adj->quantity, '35 izračunato, 30 u popisu');
        $item = Item::where('sku', 'VES-77')->first();
        $this->assertSame('30.000', app(StockPosition::class)->build($this->org, $this->today)['items']->first(fn ($x) => $x['item']->id === $item->id)['quantity']);
    }
}
