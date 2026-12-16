<?php

namespace App\Domain\Banking;

use App\Domain\Money\Money;
use App\Models\FxRate;

/**
 * Protivvrijednost u KM po kursu NA DAN, nikad po današnjem kursu (codex 4.2).
 * Redoslijed: KM protivvrijednost iz samog izvoda → fiksni kurs (EUR) → tabela fx_rates za taj datum → null.
 */
class FxConverter
{
    /** @return array{amount_bam: ?string, fx_rate: ?string, source: ?string} */
    public function toBam(string $amount, string $currency, string $date, ?string $bamFromStatement = null): array
    {
        if ($currency === 'BAM') {
            return ['amount_bam' => Money::add($amount), 'fx_rate' => '1.00000000', 'source' => 'base'];
        }
        if ($bamFromStatement !== null) {
            $rate = Money::isZero($amount) ? null : Money::abs(Money::div($bamFromStatement, $amount, 8));

            return ['amount_bam' => Money::add($bamFromStatement), 'fx_rate' => $rate, 'source' => 'statement'];
        }
        $fixed = config('banking.fixed_rates_to_bam.'.$currency);
        if ($fixed !== null) {
            return ['amount_bam' => self::convert($amount, $fixed), 'fx_rate' => bcadd($fixed, '0', 8), 'source' => 'fixed'];
        }
        $rate = $this->rateFor($currency, $date);
        if ($rate !== null) {
            return ['amount_bam' => self::convert($amount, $rate), 'fx_rate' => bcadd($rate, '0', 8), 'source' => 'fx_rates'];
        }

        return ['amount_bam' => null, 'fx_rate' => null, 'source' => null];
    }

    /** Iznos × kurs s punom preciznošću kursa (5+ decimala), pa zaokruženo na 4 decimale. */
    public static function convert(string $amount, string $rate): string
    {
        return Money::round(bcmul(Money::add($amount), $rate, 10), 4);
    }

    public function rateFor(string $currency, string $date): ?string
    {
        $fixed = config('banking.fixed_rates_to_bam.'.$currency);
        if ($fixed !== null) {
            return bcadd($fixed, '0', 8);
        }
        $row = FxRate::query()
            ->where('currency', $currency)
            ->whereDate('rate_date', $date)
            ->orderByRaw("case source when 'cbbh' then 0 when 'bank_statement' then 1 else 2 end")
            ->first();

        return $row?->rate_to_bam;
    }
}
