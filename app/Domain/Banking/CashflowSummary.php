<?php

namespace App\Domain\Banking;

use App\Domain\Money\Money;
use App\Models\Transaction;

/**
 * Konsolidovani novčani tok organizacije za period, u KM (amount_bam po kursu na dan).
 * Interni prenosi i konverzije nisu tok. Krediti su odvojeni: povlačenje nije prodaja, otplata glavnice utiče na
 * novac, ne na poslovni rashod. Kursna revalorizacija bez prometa nije tok. Nedostupna protivvrijednost nije nula:
 * broji se u unavailable_count i isključuje iz zbirova.
 */
class CashflowSummary
{
    /**
     * @return array{
     *   inflows_external:string, outflows_external:string, net_external:string,
     *   operating_in:string, operating_out:string, interest:string, fees:string,
     *   loan_drawdowns:string, loan_principal:string, owner_in:string, owner_out:string,
     *   investing_in:string, investing_out:string,
     *   internal_transfers:string, fx_conversions:string, noncash_bam:string,
     *   management_net:string, cash_change:string, unavailable_count:int, unclassified_count:int
     * }
     */
    public static function consolidated(int $organizationId, string $from, string $to): array
    {
        $rows = Transaction::query()
            ->where('organization_id', $organizationId)
            ->whereDate('booked_on', '>=', $from)
            ->whereDate('booked_on', '<=', $to)
            ->get(['amount', 'amount_bam', 'currency', 'kind', 'flow_class']);

        $s = array_fill_keys([
            'inflows_external', 'outflows_external', 'operating_in', 'operating_out', 'interest', 'fees',
            'loan_drawdowns', 'loan_principal', 'owner_in', 'owner_out', 'investing_in', 'investing_out',
            'internal_transfers', 'fx_conversions', 'noncash_bam', 'cash_change',
        ], '0.0000');
        $unavailable = 0;
        $unclassified = 0;

        foreach ($rows as $tx) {
            $bam = $tx->amount_bam;
            if ($bam === null) {
                $unavailable++;

                continue;
            }
            $isIn = Money::cmp($bam, '0') > 0;
            $abs = Money::abs($bam);
            switch ($tx->kind) {
                case 'internal_transfer':
                    if (! $isIn) {
                        $s['internal_transfers'] = Money::add($s['internal_transfers'], $abs);
                    }

                    continue 2;
                case 'fx_conversion':
                    if (! $isIn) {
                        $s['fx_conversions'] = Money::add($s['fx_conversions'], $abs);
                    }
                    // razlika u KM između odliva i priliva konverzije je trošak konverzije; ne ulazi u eksterne tokove ovdje
                    continue 2;
                case 'fx_revaluation':
                    $s['noncash_bam'] = Money::add($s['noncash_bam'], $bam);

                    continue 2;
            }

            $s['cash_change'] = Money::add($s['cash_change'], $bam);
            switch ($tx->kind) {
                case 'loan_drawdown':
                    $s['loan_drawdowns'] = Money::add($s['loan_drawdowns'], $abs);
                    break;
                case 'loan_principal':
                    $s['loan_principal'] = Money::add($s['loan_principal'], $abs);
                    break;
                case 'interest':
                    $s['interest'] = Money::add($s['interest'], $abs);
                    $s['outflows_external'] = Money::add($s['outflows_external'], $abs);
                    break;
                case 'fee':
                    $s['fees'] = Money::add($s['fees'], $abs);
                    $s['outflows_external'] = Money::add($s['outflows_external'], $abs);
                    break;
                case 'owner':
                    $s[$isIn ? 'owner_in' : 'owner_out'] = Money::add($s[$isIn ? 'owner_in' : 'owner_out'], $abs);
                    break;
                default:
                    if ($tx->kind === 'unclassified') {
                        $unclassified++;
                    }
                    if ($tx->flow_class === 'investing') {
                        $s[$isIn ? 'investing_in' : 'investing_out'] = Money::add($s[$isIn ? 'investing_in' : 'investing_out'], $abs);
                    } else {
                        $s[$isIn ? 'operating_in' : 'operating_out'] = Money::add($s[$isIn ? 'operating_in' : 'operating_out'], $abs);
                    }
                    $s[$isIn ? 'inflows_external' : 'outflows_external'] = Money::add($s[$isIn ? 'inflows_external' : 'outflows_external'], $abs);
            }
        }

        $s['net_external'] = Money::sub($s['inflows_external'], $s['outflows_external']);
        // Upravljački pogled (codex 4.3): stvarni eksterni prilivi minus odlivi, uključujući prenose vlasniku,
        // bez bankarske glavnice i internih prenosa.
        $s['management_net'] = Money::sub(Money::sub($s['net_external'], $s['owner_out']), Money::neg($s['owner_in']));
        $s['unavailable_count'] = $unavailable;
        $s['unclassified_count'] = $unclassified;

        return $s;
    }
}
