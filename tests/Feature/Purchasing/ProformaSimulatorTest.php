<?php

namespace Tests\Feature\Purchasing;

use App\Domain\Purchasing\ProformaInput;
use App\Domain\Purchasing\ProformaSimulator;
use App\Models\PurchaseOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Treasury\TreasuryFixtures;
use Tests\TestCase;

/** Simulator proforme (codex 5): nabavni trošak ≠ novac za uvoz, PDV se vraća, varijante, najniži saldo, budžet uz MOQ i pakovanje, sezona. */
class ProformaSimulatorTest extends TestCase
{
    use RefreshDatabase, TreasuryFixtures;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Carbon::parse('2026-12-16');
        $this->makeOrganization();
    }

    private function input(array $over = []): ProformaInput
    {
        return ProformaInput::fromArray(array_merge([
            'currency' => 'EUR', 'quantity' => 1000, 'unit_price' => '10', 'discount_pct' => '0', 'fx_rate' => '2', 'advance_pct' => '30',
            'order_date' => '2026-12-16', 'production_days' => 30, 'transit_days' => 10, 'freight_bam' => '1000', 'customs_duty_pct' => '10',
            'forwarding_bam' => '300', 'import_vat_pct' => '17', 'vat_refund_days' => 30, 'fx_risk_pct' => '5', 'moq' => 200, 'pack_size' => 50,
        ], $over));
    }

    public function test_landed_cost_is_separate_from_cash_needed_and_vat_comes_back(): void
    {
        $c = app(ProformaSimulator::class)->calculate($this->input(), '2');

        $this->assertSame('10000.00', $c['goods']);            // 1000 × 10 EUR
        $this->assertSame('20000.00', $c['goods_bam']);        // kurs 2
        $this->assertSame('2100.00', $c['duty_bam']);          // 10 % od (20.000 + 1.000)
        $this->assertSame('23400.00', $c['landed_cost_bam']);  // 20.000 + 1.000 + 2.100 + 300
        $this->assertSame('3978.00', $c['import_vat_bam']);    // 17 % od 23.400
        $this->assertSame('27378.00', $c['cash_for_import_bam']);
        $this->assertSame('23.40', $c['unit_landed_bam']);
        $this->assertSame('1000.00', $c['fx_risk_bam']);       // 5 % od 20.000
        $this->assertSame('2026-12-16', $c['advance_date']);
        $this->assertSame('2027-01-15', $c['balance_date']);
        $this->assertSame('2027-01-25', $c['receipt_date']);
        $this->assertSame('2027-02-24', $c['vat_refund_date']);
        $schedule = collect($c['schedule'])->keyBy('label');
        $this->assertSame('-6000.00', $schedule['Avans dobavljaču']['amount_bam']);           // 30 % od 20.000
        $this->assertSame('-14000.00', $schedule['Ostatak prije otpreme']['amount_bam']);
        $this->assertSame('-7378.00', $schedule['Uvoz: prevoz, carina, špedicija, uvozni PDV']['amount_bam']); // 1.000 + 2.100 + 300 + 3.978
        $this->assertSame('3978.00', $schedule['Povrat / odbitak uvoznog PDV-a']['amount_bam']);
        $this->assertSame('estimated', $schedule['Povrat / odbitak uvoznog PDV-a']['certainty'], 'povrat je procjena, ne diže „koliko smijem“');
    }

    public function test_without_rate_bam_amounts_stay_unknown(): void
    {
        $c = app(ProformaSimulator::class)->calculate($this->input(['fx_rate' => '', 'currency' => 'USD']), null);
        $this->assertSame('10000.00', $c['goods']);
        $this->assertNull($c['goods_bam']);
        $this->assertNull($c['cash_for_import_bam']);
    }

    public function test_quantity_within_budget_respects_pack_and_moq(): void
    {
        $s = app(ProformaSimulator::class);
        // Po komadu pri uvozu: 10 × 2 × 1,10 × 1,17 = 25,74 KM; fiksno: (1000 × 1,10 + 300) × 1,17 = 1.638 KM
        $this->assertSame(700, $s->quantityWithinBudget($this->input(['budget_bam' => '20000']), '2'));   // (20000−1638)/25,74 = 713 → 700 po pakovanju
        $this->assertSame(0, $s->quantityWithinBudget($this->input(['budget_bam' => '5000']), '2'), 'ispod MOQ 200 → 0');
        $this->assertNull($s->quantityWithinBudget($this->input(), '2'), 'bez budžeta nema odgovora');
    }

    public function test_variants_lowest_balance_credit_and_season_warning(): void
    {
        $account = $this->makeAccount('KM', 'BAM', '30000.00', $this->today->copy()->subDay());
        $this->acceptedStatement($account, $this->today->copy()->subDay());
        $scenario = $this->makeScenario();
        $this->setReserve('10000.00');

        $r = app(ProformaSimulator::class)->simulate($this->org, $scenario, $this->input(['season_end' => '2027-01-20']), $this->today);

        $v = $r['variants'];
        $this->assertSame(['regular', 'reduced', 'deferred', 'none'], array_keys($v));
        $this->assertSame(500, $v['reduced']['quantity']);
        $this->assertSame('2027-01-15', $v['deferred']['order_date']);
        $this->assertSame(0, $v['none']['quantity']);
        $this->assertSame('30000.00', $v['none']['projection']['lowest'], 'bez kupovine saldo ostaje');
        // Redovna: 30.000 − 6.000 − 14.000 − 7.378 = 2.622 najniže (25.1.), povrat 24.2. je izvan prikaza najnižeg
        $this->assertSame('2622.00', $v['regular']['projection']['lowest']);
        $this->assertSame('2027-01-25', $v['regular']['projection']['lowest_date']);
        $this->assertSame('2027-01-25', $v['regular']['projection']['below_reserve_from'], '15.1. je tačno na rezervi (10.000), ispod tek 25.1.');
        $this->assertSame('7378.00', $v['regular']['needed_credit']);
        $this->assertNotNull($v['regular']['season_warning'], 'prijem 25.1. je poslije kraja sezone 20.1.');
        $this->assertNotNull($v['reduced']['season_warning'], 'smanjena ima isti datum prijema, pa isto upozorenje');
        $this->assertSame('0.00', $v['none']['needed_credit']);
    }

    public function test_saving_with_variant_creates_order_in_plan_and_invoice_link_reduces_it(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $account = $this->makeAccount('KM', 'BAM', '30000.00', $this->today->copy()->subDay());
        $this->acceptedStatement($account, $this->today->copy()->subDay());
        $this->makeScenario();
        $partner = $this->partner('Vesna d.o.o.');
        $partner->forceFill(['is_supplier' => true])->save();
        $milos = \App\Models\User::create(['name' => 'Miloš', 'email' => 'm@test.local', 'password' => 'x', 'organization_id' => $this->org->id]);
        $milos->assignRole(\App\Domain\Access\Permissions::ROLE_DIREKTOR);

        $this->actingAs($milos)->post('/nabavka/simulacija', ['name' => 'Test', 'partner_id' => $partner->id, 'variant' => 'regular', 'order_number' => 'PO-T-1', 'brand' => 'Vesna', 'inputs' => $this->input()->toArray()])->assertRedirect();

        $order = PurchaseOrder::where('number', 'PO-T-1')->first();
        $this->assertSame('10000.0000', $order->total_amount);
        $this->assertSame('EUR', $order->currency);
        $this->assertSame('2027-01-25', $order->expected_on->toDateString());
        $events = \App\Models\PlanEvent::where('source_type', PurchaseOrder::class)->where('source_id', $order->id)->orderBy('due_on')->get();
        $this->assertCount(2, $events, 'avans i ostatak u valuti narudžbe');
        $this->assertSame('-3000.0000', $events[0]->amount);
        $this->assertSame('-7000.0000', $events[1]->amount);
        $this->assertTrue((bool) $events[0]->is_probable);

        // Faktura za 4.000 EUR vezana: nefakturisano 6.000 → raspored skaliran (1.800 + 4.200)
        $invoice = $this->invoice($partner, 'F-1', '4000.00', $this->today->copy()->addDays(30), 'approved', ['currency' => 'EUR']);
        $this->actingAs($milos)->post("/nabavka/narudzba/{$order->id}/faktura", ['invoice_id' => $invoice->id])->assertRedirect();
        $events = \App\Models\PlanEvent::where('source_type', PurchaseOrder::class)->where('source_id', $order->id)->orderBy('due_on')->get();
        $this->assertSame('-1800.0000', $events[0]->amount);
        $this->assertSame('-4200.0000', $events[1]->amount);

        // Prijem cijele narudžbe: događaji narudžbe realizovani (fakture nose dalje)
        $this->actingAs($milos)->post("/nabavka/narudzba/{$order->id}/prijem", ['number' => 'PR-1', 'received_on' => '2027-01-25', 'total_amount' => '10000'])->assertRedirect();
        $this->assertSame('received', $order->fresh()->status);
        $this->assertSame(['realized', 'realized'], \App\Models\PlanEvent::where('source_type', PurchaseOrder::class)->where('source_id', $order->id)->pluck('status')->all());
    }
}
