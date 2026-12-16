<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use App\Domain\Settings\Settings;
use App\Models\BankAccount;
use App\Models\ForecastError;
use App\Models\ForecastSnapshot;
use App\Models\Organization;
use App\Models\Scenario;
use App\Models\Transaction;
use Illuminate\Support\Carbon;

/**
 * Snimanje verzija prognoze i mjerenje greške po sedmici (codex 4.3).
 */
class Snapshots
{
    public function __construct(
        private readonly ForecastEngine $engine,
        private readonly SpendToday $spendToday,
        private readonly Calendar $calendar,
        private readonly FxConverter $fx,
        private readonly Settings $settings,
    ) {}

    public function snapshot(Organization $organization, Scenario $scenario, Carbon $asOf): ForecastSnapshot
    {
        $asOf = $asOf->copy()->startOfDay();
        $horizon = (int) $this->settings->get(Settings::HORIZON_DAYS, $organization->id);
        $forecast = $this->engine->project($organization, $scenario, $asOf, $horizon);
        $spend = $this->spendToday->calculate($organization, $scenario, $asOf);

        $daily = [];
        foreach ($forecast->days as $day) {
            $daily[] = [
                'date' => $day['date'],
                'consolidated' => $day['consolidated'],
                'accounts' => array_map(fn ($a) => ['closing' => $a['closing'], 'available' => $a['available'], 'inflow' => $a['inflow'], 'outflow' => $a['outflow']], $day['accounts']),
            ];
        }
        $weeks = array_map(function ($w) {
            unset($w['days']);

            return $w;
        }, $this->calendar->thirteenWeeks($forecast));

        $snapshot = ForecastSnapshot::query()
            ->where('organization_id', $organization->id)
            ->where('scenario_id', $scenario->id)
            ->whereDate('as_of', $asOf->toDateString())
            ->first() ?? new ForecastSnapshot(['organization_id' => $organization->id, 'scenario_id' => $scenario->id, 'as_of' => $asOf->toDateString()]);
        $snapshot->fill([
            'horizon_days' => $horizon,
            'daily' => $daily,
            'summary' => [
                'spend_today' => $spend->toArray(),
                'weeks' => $weeks,
                'warnings' => $forecast->warnings,
                'events_count' => count($forecast->events),
                'unassigned_count' => count($forecast->unassigned),
            ],
        ]);
        $snapshot->save();

        return $snapshot;
    }

    /**
     * Poredi snimak s ostvarenim eksternim transakcijama po sedmici (samo sedmice koje su cijele prošle do $today).
     * Interni prenosi i konverzije nisu novčani tok pa se ne broje.
     *
     * @return list<ForecastError>
     */
    public function measure(ForecastSnapshot $snapshot, Carbon $today): array
    {
        $today = $today->copy()->startOfDay();
        $accountIds = BankAccount::query()->where('organization_id', $snapshot->organization_id)->pluck('id');
        $byWeek = [];
        foreach ($snapshot->daily as $day) {
            $weekStart = Carbon::parse($day['date'])->startOfWeek(Carbon::MONDAY)->toDateString();
            $byWeek[$weekStart] ??= ['inflow' => '0', 'outflow' => '0', 'complete' => true];
            if ($day['consolidated'] === null) {
                $byWeek[$weekStart]['complete'] = false;

                continue;
            }
            $byWeek[$weekStart]['inflow'] = Money::add($byWeek[$weekStart]['inflow'], $day['consolidated']['inflow']);
            $byWeek[$weekStart]['outflow'] = Money::add($byWeek[$weekStart]['outflow'], $day['consolidated']['outflow']);
        }

        $errors = [];
        foreach ($byWeek as $weekStart => $forecastWeek) {
            $start = Carbon::parse($weekStart);
            $end = $start->copy()->addDays(6);
            if ($end->gte($today)) {
                continue;
            }
            $transactions = Transaction::query()
                ->whereIn('bank_account_id', $accountIds)
                ->whereDate('booked_on', '>=', $start->toDateString())
                ->whereDate('booked_on', '<=', $end->toDateString())
                ->whereNotIn('kind', ['internal_transfer', 'fx_conversion'])
                ->get();
            $actualIn = '0';
            $actualOut = '0';
            $complete = true;
            foreach ($transactions as $t) {
                $bam = $t->amount_bam ?? $this->fx->toBam((string) $t->amount, $t->currency, $t->booked_on);
                if ($bam === null) {
                    $complete = false;

                    continue;
                }
                if (Money::cmp($bam, '0') >= 0) {
                    $actualIn = Money::add($actualIn, $bam);
                } else {
                    $actualOut = Money::add($actualOut, $bam);
                }
            }
            $error = ForecastError::query()
                ->where('forecast_snapshot_id', $snapshot->id)
                ->whereDate('week_start', $start->toDateString())
                ->first() ?? new ForecastError(['forecast_snapshot_id' => $snapshot->id, 'week_start' => $start->toDateString()]);
            $error->fill([
                'forecast_inflow' => $forecastWeek['complete'] ? $forecastWeek['inflow'] : null,
                'forecast_outflow' => $forecastWeek['complete'] ? $forecastWeek['outflow'] : null,
                'actual_inflow' => $complete ? $actualIn : null,
                'actual_outflow' => $complete ? $actualOut : null,
            ]);
            $error->save();
            $errors[] = $error;
        }

        return $errors;
    }
}
