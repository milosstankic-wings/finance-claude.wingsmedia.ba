<?php

namespace Tests\Feature\Treasury;

use App\Domain\Treasury\Calendar;
use App\Domain\Treasury\ForecastEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CalendarTest extends TestCase
{
    use RefreshDatabase, TreasuryFixtures;

    public function test_trinaest_sedmica_od_ponedjeljka_sa_zbirovima(): void
    {
        $today = Carbon::parse('2026-12-16'); // srijeda
        $this->makeOrganization();
        $km = $this->makeAccount('NLB KM', 'BAM', '10000.00', $today);
        $scenario = $this->makeScenario();
        $this->planEvent('Odliv prve sedmice', '-1000.00', $today->copy()->addDay());
        $this->planEvent('Priliv druge sedmice', '3000.00', Carbon::parse('2026-12-22'));
        $this->planEvent('Odliv druge sedmice', '-500.00', Carbon::parse('2026-12-27'));

        $forecast = app(ForecastEngine::class)->project($this->org, $scenario, $today, 91);
        $weeks = app(Calendar::class)->thirteenWeeks($forecast);

        $this->assertCount(13, $weeks);
        $this->assertSame('2026-12-14', $weeks[0]['week_start']);
        $this->assertSame('2026-12-20', $weeks[0]['week_end']);
        $this->assertCount(5, $weeks[0]['days']); // srijeda do nedjelje
        $this->assertSame('-1000.0000', $weeks[0]['outflow']);
        $this->assertSame('9000.0000', $weeks[0]['lowest_available']);
        $this->assertSame('2026-12-21', $weeks[1]['week_start']);
        $this->assertSame('3000.0000', $weeks[1]['inflow']);
        $this->assertSame('-500.0000', $weeks[1]['outflow']);
        $this->assertSame('2500.0000', $weeks[1]['net']);
        $this->assertSame('11500.0000', $weeks[1]['closing']);
        $this->assertSame('2027-03-08', $weeks[12]['week_start']);
        $this->assertSame('2027-03-14', $weeks[12]['week_end']);
        foreach ($weeks as $i => $week) {
            $this->assertSame($i + 1, $week['week_no']);
            $this->assertSame(1, Carbon::parse($week['week_start'])->dayOfWeekIso);
        }

        $months = app(Calendar::class)->monthly($forecast, 18);
        $this->assertSame('2026-12', $months[0]['month']);
        $this->assertSame('2027-03', $months[3]['month']);
        $this->assertCount(4, $months); // projekcija od 91 dan pokriva 4 mjeseca
        $this->assertFalse($months[3]['complete'] && count($months) > 4);
    }
}
