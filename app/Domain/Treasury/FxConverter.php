<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use App\Models\FxRate;
use Illuminate\Support\Carbon;

/**
 * Kurs prema KM za datum. Fiksni kursevi iz konfiguracije, ostalo iz fx_rates (posljednji kurs na ili prije datuma).
 * Bez kursa vraća null: istorija se nikad ne preračunava današnjim kursom, a nepoznato nije nula.
 */
class FxConverter
{
    /** @var array<string, ?string> */
    private array $cache = [];

    public function rateToBam(string $currency, Carbon|string $date): ?string
    {
        $fixed = config('treasury.fixed_rates', []);
        if (isset($fixed[$currency])) {
            return (string) $fixed[$currency];
        }
        $dateString = $date instanceof Carbon ? $date->toDateString() : $date;
        $key = $currency.'@'.$dateString;
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }
        $rows = FxRate::query()
            ->where('currency', $currency)
            ->whereDate('rate_date', '<=', $dateString)
            ->orderByDesc('rate_date')
            ->get();
        if ($rows->isEmpty()) {
            return $this->cache[$key] = null;
        }
        $latestDate = $rows->first()->rate_date;
        $sameDay = $rows->filter(fn ($r) => Carbon::parse($r->rate_date)->isSameDay(Carbon::parse($latestDate)));
        $priority = config('treasury.fx_source_priority', []);
        $chosen = $sameDay->sortBy(fn ($r) => array_search($r->source, $priority, true) === false ? 99 : array_search($r->source, $priority, true))->first();

        return $this->cache[$key] = (string) $chosen->rate_to_bam;
    }

    public function toBam(?string $amount, string $currency, Carbon|string $date): ?string
    {
        if ($amount === null) {
            return null;
        }
        $rate = $this->rateToBam($currency, $date);

        return $rate === null ? null : $this->applyRate($amount, $rate);
    }

    /** Množenje punom preciznošću kursa (8 decimala), rezultat zaokružen na 4 decimale iznosa. */
    public function applyRate(string $amount, string $rate): string
    {
        return Money::round(bcmul($amount, $rate, 8), 4);
    }
}
