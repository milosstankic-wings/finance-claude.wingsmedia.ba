<?php

namespace App\Domain\Banking;

use App\Domain\Money\Money;
use App\Models\Organization;
use App\Models\Transaction;
use Illuminate\Support\Carbon;

/**
 * Pazar radnji s bankovnih izvoda: naplata karticom po terminalu, provizija banke i polog gotovine.
 * Povrat kupcu na karticu umanjuje pazar radnje na dan povrata.
 * Kartice idu na dan prodaje (vrijeme s terminala), a gotovina na dan pologa, jer izvod ne zna kad je prodato.
 * Samo čitanje postojećih transakcija: ovo je već u stanju računa i nigdje se ne dodaje ponovo.
 */
class ShopTakings
{
    /** Banka knjiži prodaju najviše nekoliko dana kasnije, pa se izvodi čitaju malo preko kraja perioda. */
    private const BOOKING_LAG_DAYS = 10;

    /**
     * @param  'day'|'month'  $by
     * @return array{
     *   rows: array<string, array{cards: array<string, string>, cards_total: string, cash: string, total: string}>,
     *   shops: array<string, array{name: string, gross: string, refunds: string, fee: string, fee_pct: ?string}>,
     *   totals: array{cards: string, cash: string, refunds: string, fee: string, total: string}
     * }
     */
    public function between(int $organizationId, Carbon $from, Carbon $to, string $by = 'day'): array
    {
        $start = $from->toDateString();
        $end = $to->toDateString();
        $rows = [];
        $shops = [];
        $totals = ['cards' => '0', 'cash' => '0', 'refunds' => '0', 'fee' => '0', 'total' => '0'];
        $transactions = Transaction::where('organization_id', $organizationId)->where('source_type', 'statement')->where('currency', 'BAM')
            ->whereDate('booked_on', '>=', $start)->whereDate('booked_on', '<=', $to->copy()->addDays(self::BOOKING_LAG_DAYS)->toDateString())
            ->where(fn ($q) => $q->where('description', 'like', '%Term ID%')->orWhere('description', 'like', '%polog pazara%')->orWhere('counterparty_name', 'like', '%polog pazara%'))
            ->orderBy('booked_on')->orderBy('id')->get(['id', 'booked_on', 'value_date', 'amount', 'description', 'counterparty_name']);

        $owner = $this->ownerName($organizationId);
        foreach ($transactions as $t) {
            $card = CardTerminalLine::parse((string) $t->description);
            $date = $card?->soldOn ?? ($t->value_date ?? $t->booked_on)->toDateString();
            if ($date < $start || $date > $end) {
                continue;
            }
            if ($card === null) {
                if (Money::cmp($t->amount, '0') > 0) {
                    $this->addTo($rows, $totals, $by === 'month' ? substr($date, 0, 7) : $date, null, $t->amount);
                }

                continue;
            }
            $known = config('retail.terminals')[$card->terminal] ?? null;
            if ($known === null && ! str_contains(mb_strtolower((string) $t->description), $owner)) {
                continue; // kupovina karticom firme na tuđem terminalu
            }
            $shops[$card->terminal] ??= ['name' => $known ?? 'Terminal '.$card->terminal, 'gross' => '0', 'refunds' => '0', 'fee' => '0', 'fee_pct' => null];
            $shop = &$shops[$card->terminal];
            if ($card->isFullAmount($t->amount)) {
                $shop['gross'] = Money::add($shop['gross'], $t->amount); // povrat kupcu je odliv i umanjuje pazar
                if (Money::cmp($t->amount, '0') < 0) {
                    $shop['refunds'] = Money::sub($shop['refunds'], $t->amount);
                    $totals['refunds'] = Money::sub($totals['refunds'], $t->amount);
                }
                $this->addTo($rows, $totals, $by === 'month' ? substr($date, 0, 7) : $date, $card->terminal, $t->amount);
            } else {
                $shop['fee'] = Money::sub($shop['fee'], $t->amount); // uz povrat kupcu banka vraća i proviziju
                $totals['fee'] = Money::sub($totals['fee'], $t->amount);
            }
            unset($shop);
        }
        krsort($rows);
        foreach ($shops as $terminal => $s) {
            $shops[$terminal]['fee_pct'] = Money::isZero($s['gross']) ? null : Money::round(Money::mul(Money::div($s['fee'], $s['gross']), '100'), 1);
        }
        $order = array_flip(array_keys(config('retail.terminals')));
        uksort($shops, fn ($a, $b) => [$order[$a] ?? 999, $a] <=> [$order[$b] ?? 999, $b]);

        return ['rows' => $rows, 'shops' => $shops, 'totals' => $totals];
    }

    private function addTo(array &$rows, array &$totals, string $key, ?string $terminal, string $amount): void
    {
        $rows[$key] ??= ['cards' => [], 'cards_total' => '0', 'cash' => '0', 'total' => '0'];
        $part = $terminal === null ? 'cash' : 'cards_total';
        $total = $terminal === null ? 'cash' : 'cards';
        $rows[$key][$part] = Money::add($rows[$key][$part], $amount);
        $rows[$key]['total'] = Money::add($rows[$key]['total'], $amount);
        $totals[$total] = Money::add($totals[$total], $amount);
        $totals['total'] = Money::add($totals['total'], $amount);
        if ($terminal !== null) {
            $rows[$key]['cards'][$terminal] = Money::add($rows[$key]['cards'][$terminal] ?? '0', $amount);
        }
    }

    /** Prve dvije riječi naziva firme, kako pišu uz terminal na izvodu. */
    private function ownerName(int $organizationId): string
    {
        return mb_strtolower(implode(' ', array_slice(preg_split('/\s+/', trim((string) Organization::whereKey($organizationId)->value('name'))), 0, 2)));
    }
}
