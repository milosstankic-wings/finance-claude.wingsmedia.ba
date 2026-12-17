<?php

namespace Tests\Feature\Banking;

use App\Domain\Banking\ShopTakings;
use App\Domain\Banking\TransactionClassifier;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Pazar radnji s izvoda: kartice po terminalu na dan prodaje, gotovina na dan pologa, provizija odvojeno. */
class ShopTakingsTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 9));
        config(['retail.terminals' => ['XX000001' => 'Radnja A', 'XX000002' => 'Radnja B']]);
        $bank = Bank::firstOrCreate(['code' => 'nlb'], ['name' => 'NLB']);
        $this->bankAccount = BankAccount::create(['organization_id' => $this->org->id, 'bank_id' => $bank->id, 'name' => 'KM', 'account_number' => '1', 'currency' => 'BAM', 'type' => 'current', 'overdraft_limit' => '0']);
        $this->card('XX000001', '2026-12-14', '2026-12-15', '100.00', '4.00');
        $this->card('XX000001', '2026-12-14', '2026-12-15', '1,250.50', '50.02');
        $this->card('XX000002', '2026-12-11', '2026-12-14', '80.00', '2.00');
        $this->card('XX000002', '2026-11-30', '2026-12-01', '60.00', '1.50');   // prodato u novembru, proknjiženo u decembru
        $this->row('2026-12-08', '2540.00', 'Polog pazara - CDS uredjaj');
        $this->row('2026-12-08', '-2.03', 'Namirivanje duga po naknadi polog CDS uredjaj');
        $this->row('2026-12-09', '-23.00', $this->text('ZZ000009', '2026-12-08', '23.00')); // kupovina karticom firme
        $this->row('2026-12-10', '500.00', 'uplata po fakturi');
        $this->row('2026-12-16', '-100.00', $this->text('XX000001', '2026-12-15', '100.00')); // povrat kupcu
        $this->row('2026-12-16', '4.00', $this->text('XX000001', '2026-12-15', '100.00'));    // vraćena provizija
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function text(string $terminal, string $sold, string $gross): string
    {
        return "Term ID $terminal AUTH.CODE 000001 $gross BAM RADNJA Kartica 000000??????0000 VREME ".str_replace('-', '', $sold).'101500';
    }

    private function row(string $booked, string $amount, string $description): Transaction
    {
        $t = new Transaction(['organization_id' => $this->org->id, 'bank_account_id' => $this->bankAccount->id, 'booked_on' => $booked, 'amount' => $amount, 'currency' => 'BAM', 'amount_bam' => $amount,
            'counterparty_name' => 'BANKA NALOG', 'description' => $description, 'source_type' => 'statement', 'match_status' => 'unmatched']);
        app(TransactionClassifier::class)->apply($t)->save();

        return $t;
    }

    private function card(string $terminal, string $sold, string $booked, string $gross, string $fee): void
    {
        $this->row($booked, str_replace(',', '', $gross), $this->text($terminal, $sold, $gross));
        $this->row($booked, '-'.$fee, $this->text($terminal, $sold, $gross));
    }

    public function test_kartice_po_radnji_na_dan_prodaje_i_gotovina_na_dan_pologa(): void
    {
        $r = app(ShopTakings::class)->between($this->org->id, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

        $this->assertSame(['2026-12-15', '2026-12-14', '2026-12-11', '2026-12-08'], array_keys($r['rows']));
        $this->assertSame(['XX000001' => '1350.5000'], $r['rows']['2026-12-14']['cards']);
        $this->assertSame('2540.0000', $r['rows']['2026-12-08']['cash']);
        $this->assertSame(['cards' => '1330.5000', 'cash' => '2540.0000', 'refunds' => '100.0000', 'fee' => '52.0200', 'total' => '3870.5000'], $r['totals']);
        $this->assertSame(['Radnja A', 'Radnja B'], array_column($r['shops'], 'name'));
        $this->assertSame(['4.0', '2.5'], array_column($r['shops'], 'fee_pct'));
    }

    public function test_prodaja_zadnjeg_dana_mjeseca_ostaje_u_svom_mjesecu(): void
    {
        $r = app(ShopTakings::class)->between($this->org->id, Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'), 'month');

        $this->assertSame(['2026-12', '2026-11'], array_keys($r['rows']));
        $this->assertSame('60.0000', $r['rows']['2026-11']['cards_total']);
    }

    public function test_kupovina_karticom_firme_nije_ni_pazar_ni_provizija(): void
    {
        $kinds = Transaction::where('amount', '<', 0)->where('description', 'like', 'Term ID%')->get()->groupBy('kind')->map->count();

        $this->assertSame(['external' => 2, 'fee' => 4], $kinds->sortKeys()->all());
        $this->assertArrayNotHasKey('ZZ000009', app(ShopTakings::class)->between($this->org->id, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))['shops']);
    }

    public function test_reclassify_ispravlja_ranije_uvezene_povrate_i_kupovine(): void
    {
        Transaction::where('amount', '<', 0)->where('description', 'like', 'Term ID%')->update(['kind' => 'fee', 'flow_class' => 'operating']);

        $this->artisan('banking:reclassify')->expectsOutput('Promijenjena vrsta: 2')->assertSuccessful();
    }

    public function test_ekran_se_vidi_samo_uz_pravo_na_banke(): void
    {
        $this->actingAs($this->milos)->get('/banke/pazar')->assertOk()->assertSee('Radnja A')->assertSee('1.330,50')->assertDontSee('??????');
        $this->get('/banke/pazar?mjesec=2026-02')->assertOk()->assertSee('nema pazara za ovaj mjesec');
        $this->get('/banke')->assertOk()->assertSee('Pazar radnji');

        $this->milos->syncRoles(['veleprodaja']);
        $this->actingAs($this->milos->fresh())->get('/banke/pazar')->assertForbidden();
    }
}
