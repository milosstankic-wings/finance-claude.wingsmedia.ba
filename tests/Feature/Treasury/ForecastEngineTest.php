<?php

namespace Tests\Feature\Treasury;

use App\Domain\Treasury\ForecastEngine;
use App\Models\FxRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ForecastEngineTest extends TestCase
{
    use RefreshDatabase, TreasuryFixtures;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Carbon::parse('2026-12-16');
        $this->makeOrganization();
    }

    public function test_dogadjaj_bez_racuna_ide_na_podrazumijevani_racun_valute(): void
    {
        $fx = $this->makeAccount('NLB EUR', 'EUR', '100.00', $this->today, ['type' => 'fx']);
        $km = $this->makeAccount('NLB KM', 'BAM', '1000.00', $this->today);
        $kmSecond = $this->makeAccount('ASA KM', 'BAM', '500.00', $this->today);
        $scenario = $this->makeScenario();
        $this->planEvent('Plata', '-300.00', $this->today->copy()->addDay());
        $this->planEvent('Dobavljač EUR', '-50.00', $this->today->copy()->addDay(), ['currency' => 'EUR']);
        $this->planEvent('Dobavljač USD', '-10.00', $this->today->copy()->addDay(), ['currency' => 'USD']);

        $forecast = app(ForecastEngine::class)->project($this->org, $scenario, $this->today, 5);

        $day = $forecast->days[1];
        $this->assertSame('-300.0000', $day['accounts'][$km->id]['outflow']);
        $this->assertSame('0.0000', $day['accounts'][$kmSecond->id]['outflow']);
        $this->assertSame('-50.0000', $day['accounts'][$fx->id]['outflow']);
        $this->assertCount(1, $forecast->unassigned);
        $this->assertStringContainsString('nema račun', $forecast->warnings[0]);
        // konsolidovano u KM: 1000 + 500 + 100×1,95583 − 300 − 50×1,95583
        $this->assertSame('1297.7915', $day['consolidated']['closing']);
    }

    public function test_konzervativni_scenarij_iskljucuje_procijenjene_prilive_i_pomjera_naplatu(): void
    {
        $km = $this->makeAccount('NLB KM', 'BAM', '1000.00', $this->today);
        $conservative = $this->makeScenario('conservative', ['naplata_kasni_dana' => 3, 'vjerovatne_obaveze' => 'uključene', 'procijenjeni_prilivi' => 'isključeni'], false);
        $optimistic = $this->makeScenario('optimistic', ['naplata_kasni_dana' => 0, 'vjerovatne_obaveze' => 'isključene', 'procijenjeni_prilivi' => 'uključeni'], false);
        $this->planEvent('Procjena kurira', '400.00', $this->today->copy()->addDay(), ['certainty' => 'estimated']);
        $this->planEvent('Kupac plaća', '600.00', $this->today->copy()->addDays(2), ['kind' => 'receivable', 'certainty' => 'expected']);
        $this->planEvent('Vjerovatna obaveza', '-150.00', $this->today->copy()->addDay(), ['is_probable' => true, 'certainty' => 'expected']);

        $engine = app(ForecastEngine::class);
        $c = $engine->project($this->org, $conservative, $this->today, 10);
        $o = $engine->project($this->org, $optimistic, $this->today, 10);

        $this->assertSame('0.0000', $c->days[1]['accounts'][$km->id]['inflow']);
        $this->assertSame('-150.0000', $c->days[1]['accounts'][$km->id]['outflow']);
        $this->assertSame('0.0000', $c->days[2]['accounts'][$km->id]['inflow']);
        $this->assertSame('600.0000', $c->days[5]['accounts'][$km->id]['inflow']);

        $this->assertSame('400.0000', $o->days[1]['accounts'][$km->id]['inflow']);
        $this->assertSame('0.0000', $o->days[1]['accounts'][$km->id]['outflow']);
        $this->assertSame('600.0000', $o->days[2]['accounts'][$km->id]['inflow']);
    }

    public function test_redoslijed_knjizenja_odredjuje_najnizi_saldo_u_danu(): void
    {
        $creditsFirst = $this->makeAccount('A', 'BAM', '100.00', $this->today, ['booking_order' => 'credits_first', 'overdraft_limit' => '1000']);
        $debitsFirst = $this->makeAccount('B', 'BAM', '100.00', $this->today, ['booking_order' => 'debits_first', 'overdraft_limit' => '1000']);
        $scenario = $this->makeScenario();
        foreach ([$creditsFirst, $debitsFirst] as $acc) {
            $this->planEvent('Priliv', '500.00', $this->today, ['bank_account_id' => $acc->id]);
            $this->planEvent('Odliv', '-400.00', $this->today, ['bank_account_id' => $acc->id]);
        }

        $forecast = app(ForecastEngine::class)->project($this->org, $scenario, $this->today, 1);
        $day = $forecast->days[0];

        $this->assertSame('200.0000', $day['accounts'][$creditsFirst->id]['closing']);
        $this->assertSame('100.0000', $day['accounts'][$creditsFirst->id]['intraday_low']);
        $this->assertSame('200.0000', $day['accounts'][$debitsFirst->id]['closing']);
        $this->assertSame('-300.0000', $day['accounts'][$debitsFirst->id]['intraday_low']);
        $this->assertSame('-1000.0000', $day['accounts'][$debitsFirst->id]['allowed_floor']);
    }

    public function test_bez_kursa_usd_konsolidovano_je_nedostupno_a_sa_kursom_na_dan_radi(): void
    {
        $this->makeAccount('NLB KM', 'BAM', '1000.00', $this->today);
        $usd = $this->makeAccount('NLB USD', 'USD', '100.00', $this->today, ['type' => 'fx']);
        $scenario = $this->makeScenario();

        $engine = app(ForecastEngine::class);
        $without = $engine->project($this->org, $scenario, $this->today, 2);
        $this->assertNull($without->days[0]['consolidated']);
        $this->assertSame(['USD'], $without->days[0]['missing_fx']);
        $this->assertStringContainsString('Nedostaje kurs USD', implode(' ', $without->warnings));

        FxRate::create(['rate_date' => $this->today->copy()->subDay()->toDateString(), 'currency' => 'USD', 'rate_to_bam' => '1.80000000', 'source' => 'cbbh']);
        $with = app(ForecastEngine::class)->project($this->org, $scenario, $this->today, 2);
        $this->assertSame('1180.0000', $with->days[0]['consolidated']['closing']);

        // USD račun sa nulom i bez prometa ne traži kurs
        $usd->update(['opening_balance' => '0']);
        FxRate::query()->delete();
        $zero = app(ForecastEngine::class)->project($this->org, $scenario, $this->today, 2);
        $this->assertSame('1000.0000', $zero->days[0]['consolidated']['closing']);
    }

    public function test_ponovna_simulacija_sa_dodatnom_isplatom(): void
    {
        $km = $this->makeAccount('NLB KM', 'BAM', '1000.00', $this->today);
        $scenario = $this->makeScenario();
        $this->planEvent('Odliv', '-100.00', $this->today->copy()->addDay());

        $engine = app(ForecastEngine::class);
        $base = $engine->project($this->org, $scenario, $this->today, 3);
        $with = $engine->project($this->org, $scenario, $this->today, 3, ['extra_outflow' => ['bank_account_id' => $km->id, 'amount' => '250', 'date' => $this->today->toDateString()]]);

        $this->assertSame('900.0000', $base->lastDay()['accounts'][$km->id]['closing']);
        $this->assertSame('650.0000', $with->lastDay()['accounts'][$km->id]['closing']);
        $this->assertSame('750.0000', $with->days[0]['accounts'][$km->id]['closing']);
        $this->assertSame('simulation', $with->events[count($with->events) - 1]['kind']);
    }

    public function test_dospjeli_dogadjaj_prije_pocetka_ide_u_prvi_dan(): void
    {
        $km = $this->makeAccount('NLB KM', 'BAM', '1000.00', $this->today);
        $scenario = $this->makeScenario();
        $this->planEvent('Stara obaveza', '-100.00', $this->today->copy()->subDays(10), ['status' => 'overdue', 'days_overdue' => 10]);
        $this->planEvent('Realizovana', '-999.00', $this->today, ['status' => 'realized']);

        $forecast = app(ForecastEngine::class)->project($this->org, $scenario, $this->today, 2);

        $this->assertSame('-100.0000', $forecast->days[0]['accounts'][$km->id]['outflow']);
        $this->assertSame('900.0000', $forecast->days[0]['accounts'][$km->id]['closing']);
        $this->assertCount(1, $forecast->events);
        $this->assertSame(10, $forecast->events[0]['days_overdue']);
    }
}
