<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * Kalendar po danima grupisan u sedmice (ponedjeljak–nedjelja) i mjesece. Sedmični zbirovi iz konsolidovanog pogleda u KM.
 * Dani bez konsolidovanog pogleda (nedostaje kurs) ostavljaju zbir sedmice kao nedostupan.
 */
class Calendar
{
    /** @return list<array{week_no:int, week_start:string, week_end:string, days:list<array>, inflow:?string, outflow:?string, net:?string, lowest_available:?string, lowest_date:?string, closing:?string, complete:bool}> */
    public function thirteenWeeks(Forecast $forecast): array
    {
        return $this->weeks($forecast, 13);
    }

    public function weeks(Forecast $forecast, int $count): array
    {
        $tz = config('treasury.timezone', 'Europe/Sarajevo');
        $start = Carbon::parse($forecast->from, $tz)->startOfWeek(Carbon::MONDAY);
        $byDate = [];
        foreach ($forecast->days as $day) {
            $byDate[$day['date']] = $day;
        }
        $weeks = [];
        for ($w = 0; $w < $count; $w++) {
            $weekStart = $start->copy()->addWeeks($w);
            $weekEnd = $weekStart->copy()->addDays(6);
            $weeks[] = $this->aggregate($byDate, $weekStart, $weekEnd, ['week_no' => $w + 1, 'week_start' => $weekStart->toDateString(), 'week_end' => $weekEnd->toDateString()]);
        }

        return $weeks;
    }

    /** Mjesečni pregled: do $months mjeseci od početka horizonta, samo za dane koje projekcija pokriva. */
    public function monthly(Forecast $forecast, int $months = 18): array
    {
        $tz = config('treasury.timezone', 'Europe/Sarajevo');
        $start = Carbon::parse($forecast->from, $tz)->startOfMonth();
        $byDate = [];
        foreach ($forecast->days as $day) {
            $byDate[$day['date']] = $day;
        }
        $out = [];
        for ($m = 0; $m < $months; $m++) {
            $monthStart = $start->copy()->addMonths($m);
            $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();
            $row = $this->aggregate($byDate, $monthStart, $monthEnd, ['month' => $monthStart->format('Y-m'), 'month_start' => $monthStart->toDateString(), 'month_end' => $monthEnd->toDateString()]);
            if ($row['days'] === []) {
                break;
            }
            unset($row['days']);
            $out[] = $row;
        }

        return $out;
    }

    private function aggregate(array $byDate, Carbon $from, Carbon $to, array $meta): array
    {
        $inflow = '0';
        $outflow = '0';
        $lowest = null;
        $lowestDate = null;
        $closing = null;
        $days = [];
        $complete = true;
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $key = $d->toDateString();
            if (! isset($byDate[$key])) {
                continue;
            }
            $day = $byDate[$key];
            $days[] = $day;
            if ($day['consolidated'] === null) {
                $complete = false;

                continue;
            }
            $c = $day['consolidated'];
            $inflow = Money::add($inflow, $c['inflow']);
            $outflow = Money::add($outflow, $c['outflow']);
            $closing = $c['closing'];
            if ($lowest === null || Money::cmp($c['available'], $lowest) < 0) {
                $lowest = $c['available'];
                $lowestDate = $key;
            }
        }
        $hasData = $days !== [] && $complete;

        return $meta + [
            'days' => $days,
            'inflow' => $hasData ? $inflow : null,
            'outflow' => $hasData ? $outflow : null,
            'net' => $hasData ? Money::add($inflow, $outflow) : null,
            'lowest_available' => $hasData ? $lowest : null,
            'lowest_date' => $hasData ? $lowestDate : null,
            'closing' => $hasData ? $closing : null,
            'complete' => $complete && $days !== [],
        ];
    }
}
