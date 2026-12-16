<?php

namespace App\Console\Commands;

use App\Domain\Treasury\PlanEventSync;
use App\Domain\Treasury\Snapshots;
use App\Models\ForecastSnapshot;
use App\Models\Organization;
use App\Models\Scenario;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class TreasurySnapshot extends Command
{
    protected $signature = 'treasury:snapshot {--date= : Datum presjeka (Y-m-d), podrazumijevano danas}';

    protected $description = 'Sinhronizuje plan iz otvorenih faktura, snima prognozu za podrazumijevani scenarij i mjeri greške starih snimaka';

    public function handle(PlanEventSync $sync, Snapshots $snapshots): int
    {
        $today = $this->option('date') ? Carbon::parse($this->option('date')) : Carbon::today();
        $measureAfter = (int) config('treasury.measure_after_days', 7);

        foreach (Organization::all() as $organization) {
            $stats = $sync->sync($organization, $today);
            $this->line(sprintf('%s: plan sinhronizovan (novo %d, izmijenjeno %d, realizovano %d, otkazano %d)', $organization->name, $stats['created'], $stats['updated'], $stats['realized'], $stats['cancelled']));

            $scenario = Scenario::query()->where('organization_id', $organization->id)->where('is_default', true)->first()
                ?? Scenario::query()->where('organization_id', $organization->id)->orderBy('id')->first();
            if ($scenario === null) {
                $this->warn(sprintf('%s: nema scenarija, snimak preskočen', $organization->name));

                continue;
            }
            $snapshot = $snapshots->snapshot($organization, $scenario, $today);
            $spend = $snapshot->summary['spend_today'] ?? [];
            $this->line(sprintf('%s: snimak %s, scenarij %s, granica danas: %s', $organization->name, $today->format('d.m.Y'), $scenario->name,
                ($spend['confidence'] ?? '') === 'ok' ? \App\Domain\Money\Money::format($spend['max_amount_bam']) : 'Nije moguće potvrditi'));

            $old = ForecastSnapshot::query()
                ->where('organization_id', $organization->id)
                ->where('as_of', '<=', $today->copy()->subDays($measureAfter)->toDateString())
                ->get();
            foreach ($old as $oldSnapshot) {
                $errors = $snapshots->measure($oldSnapshot, $today);
                $this->line(sprintf('  greška mjerena za snimak %s: %d sedmica', Carbon::parse($oldSnapshot->as_of)->format('d.m.Y'), count($errors)));
            }
        }

        return self::SUCCESS;
    }
}
