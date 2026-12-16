<?php

namespace Tests\Feature\Treasury;

use App\Domain\Treasury\Snapshots;
use App\Models\ForecastError;
use App\Models\ForecastSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SnapshotsTest extends TestCase
{
    use RefreshDatabase, TreasuryFixtures;

    public function test_snimak_i_mjerenje_greske_po_sedmici(): void
    {
        $asOf = Carbon::parse('2026-12-14'); // ponedjeljak
        $this->makeOrganization();
        $km = $this->makeAccount('NLB KM', 'BAM', '10000.00', $asOf);
        $this->acceptedStatement($km, $asOf);
        $scenario = $this->makeScenario();
        $this->planEvent('Priliv', '3000.00', Carbon::parse('2026-12-16'));
        $this->planEvent('Odliv', '-1000.00', Carbon::parse('2026-12-18'));

        $snapshots = app(Snapshots::class);
        $snapshot = $snapshots->snapshot($this->org, $scenario, $asOf);
        $this->assertInstanceOf(ForecastSnapshot::class, $snapshot);
        $this->assertSame(91, $snapshot->horizon_days);
        $this->assertCount(91, $snapshot->daily);
        $this->assertCount(13, $snapshot->summary['weeks']);
        $this->assertArrayHasKey('spend_today', $snapshot->summary);

        $again = $snapshots->snapshot($this->org, $scenario, $asOf);
        $this->assertSame($snapshot->id, $again->id);
        $this->assertSame(1, ForecastSnapshot::count());

        // Ostvareno u prvoj sedmici: priliv 2.800 i odliv 1.200; interni prenos se ne broji.
        $this->transaction($km, Carbon::parse('2026-12-16'), '2800.00');
        $this->transaction($km, Carbon::parse('2026-12-18'), '-1200.00');
        $this->transaction($km, Carbon::parse('2026-12-17'), '-5000.00', ['kind' => 'internal_transfer', 'flow_class' => 'internal']);

        $errors = $snapshots->measure($snapshot, Carbon::parse('2026-12-23'));
        $this->assertCount(1, $errors);
        $week = ForecastError::sole();
        $this->assertSame('2026-12-14', $week->week_start->toDateString());
        $this->assertSame('3000.0000', $week->forecast_inflow);
        $this->assertSame('-1000.0000', $week->forecast_outflow);
        $this->assertSame('2800.0000', $week->actual_inflow);
        $this->assertSame('-1200.0000', $week->actual_outflow);

        $this->artisan('treasury:snapshot', ['--date' => '2026-12-23'])->assertSuccessful();
        $this->assertSame(2, ForecastSnapshot::count());
    }
}
