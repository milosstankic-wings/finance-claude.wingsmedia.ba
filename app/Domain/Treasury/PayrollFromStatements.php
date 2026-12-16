<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use App\Models\Organization;
use App\Models\PlanEvent;
use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Plate i zbirni doprinosi s bankovnih izvoda (odluka Miloša 16.12.2026).
 * Izvod pokazuje šta je plaćeno; plan za naredne mjesece je procjena po posljednjem završenom mjesecu s isplatom.
 * Uplate u tekućem mjesecu umanjuju procjenu za taj mjesec, pa se plata ne broji dvaput.
 * Neto plate i doprinosi se procjenjuju odvojeno: ako doprinosi nisu prepoznati, to se prijavljuje, ne pretpostavlja.
 */
class PayrollFromStatements
{
    public const HORIZON_MONTHS = 18;

    /** vrsta transakcije => naziv u planu */
    public const PARTS = ['payroll' => 'Plate', 'payroll_contrib' => 'Porezi i doprinosi na plate'];

    /**
     * Zbir po mjesecu knjiženja, najnoviji prvi.
     *
     * @return array{months: array<string, array<string, array{amount: string, first: string}>>, unknown: int}
     */
    public function history(Organization $organization, Carbon $today, int $months = 13): array
    {
        $rows = Transaction::where('organization_id', $organization->id)->whereIn('kind', array_keys(self::PARTS))
            ->whereDate('booked_on', '>=', $today->copy()->startOfMonth()->subMonthsNoOverflow($months - 1)->toDateString())->whereDate('booked_on', '<=', $today->toDateString())
            ->orderBy('booked_on')->get(['booked_on', 'amount', 'amount_bam', 'currency', 'kind']);
        $out = [];
        $unknown = 0;
        foreach ($rows as $t) {
            $bam = $t->currency === 'BAM' ? $t->amount : $t->amount_bam;
            if ($bam === null) {
                $unknown++;

                continue;
            }
            $month = $t->booked_on->format('Y-m');
            $out[$month][$t->kind] ??= ['amount' => '0', 'first' => $t->booked_on->toDateString()];
            $out[$month][$t->kind]['amount'] = Money::sub($out[$month][$t->kind]['amount'], $bam); // odliv je negativan
        }
        krsort($out);

        return ['months' => $out, 'unknown' => $unknown];
    }

    /**
     * Procjena po dijelu iz posljednjeg završenog mjeseca s isplatom; null kad je nema.
     *
     * @return array<string, ?array{amount: string, day: int, month: string}>
     */
    public function estimate(Organization $organization, Carbon $today): array
    {
        return $this->estimateFrom($this->history($organization, $today)['months'], $today);
    }

    /** @return array{created: int, updated: int, realized: int} */
    public function sync(Organization $organization, Carbon $today): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'realized' => 0];
        $today = $today->copy()->startOfDay();
        $months = $this->history($organization, $today)['months'];
        $current = $today->copy()->startOfMonth();
        $previous = $current->copy()->subMonthNoOverflow();

        foreach ($this->estimateFrom($months, $today) as $part => $estimate) {
            $events = PlanEvent::where('organization_id', $organization->id)->where('source_type', self::sourceType($part))->orderBy('expected_on')->orderBy('id')->get()->groupBy('source_id');
            $wanted = [];
            if ($estimate !== null) {
                // Prošli mjesec bez ijedne isplate: plata kasni ili izvod nedostaje, pa ostaje kao dospjelo.
                $paid = Money::max('0', $months[$current->format('Y-m')][$part]['amount'] ?? '0');
                $start = isset($months[$previous->format('Y-m')][$part]) ? $current : $previous;
                for ($m = $start->copy(); $m->lte($current->copy()->addMonthsNoOverflow(self::HORIZON_MONTHS)); $m->addMonthNoOverflow()) {
                    $covered = $m->lte($current) ? Money::min($paid, $estimate['amount']) : '0';
                    $paid = Money::sub($paid, $covered);
                    $wanted[(int) $m->format('Ym')] = [$m->copy()->day(min($estimate['day'], $m->daysInMonth)), Money::sub($estimate['amount'], $covered)];
                }
            }
            foreach ($wanted as $key => [$due, $remaining]) {
                $this->apply($organization, $part, $estimate, $events->get($key, collect()), $key, $due, $remaining, $today, $stats);
            }
            foreach ($events as $key => $group) {
                foreach (isset($wanted[$key]) ? [] : $group as $e) {
                    if (! in_array($e->status, ['realized', 'cancelled'], true)) {
                        // Završen mjesec s isplatom je ostvaren; ostalo je procjena koja više ne važi.
                        $e->update(['status' => $key < (int) $current->format('Ym') ? 'realized' : 'cancelled', 'days_overdue' => 0]);
                        $stats['realized']++;
                    }
                }
            }
        }

        return $stats;
    }

    public static function sourceType(string $part): string
    {
        return 'statement:'.$part;
    }

    private function estimateFrom(array $months, Carbon $today): array
    {
        $out = [];
        foreach (array_keys(self::PARTS) as $part) {
            $out[$part] = null;
            foreach ($months as $month => $data) {
                if ($month < $today->format('Y-m') && isset($data[$part]) && Money::cmp($data[$part]['amount'], '0') > 0) {
                    $out[$part] = ['amount' => $data[$part]['amount'], 'day' => Carbon::parse($data[$part]['first'])->day, 'month' => $month];
                    break;
                }
            }
        }

        return $out;
    }

    /** @param Collection<int, PlanEvent> $existing može ih biti više poslije djelimične odluke */
    private function apply(Organization $organization, string $part, array $estimate, Collection $existing, int $key, Carbon $due, string $remaining, Carbon $today, array &$stats): void
    {
        $late = $due->lt($today) ? (int) $due->diffInDays($today) : 0;
        $natural = ($late > 0 ? $today : $due)->toDateString();
        $attrs = [
            'kind' => 'payroll', 'currency' => 'BAM', 'certainty' => 'estimated', 'days_overdue' => $late, 'status' => $late > 0 ? 'overdue' : 'planned',
            'title' => sprintf('%s (procjena po izvodima za %s)', self::PARTS[$part], Carbon::parse($estimate['month'].'-01')->format('m/Y')),
        ];
        if (Money::cmp($remaining, '0') <= 0) {
            foreach ($existing->where('status', '!=', 'realized') as $e) {
                $e->update(['status' => 'realized', 'days_overdue' => 0]);
                $stats['realized']++;
            }

            return;
        }
        if ($existing->isEmpty()) {
            PlanEvent::create($attrs + [
                'organization_id' => $organization->id, 'scenario_id' => null, 'source_type' => self::sourceType($part), 'source_id' => $key, 'is_probable' => false,
                'amount' => Money::neg($remaining), 'due_on' => $due->toDateString(), 'expected_on' => $natural, 'created_by' => null,
            ]);
            $stats['created']++;

            return;
        }
        // Zbir svih dijelova uvijek je tačno ono što je preostalo: odluka mijenja datume i podjelu, ne ukupno.
        $left = $remaining;
        $last = $existing->keys()->last();
        foreach ($existing as $i => $e) {
            $amount = $i === $last ? $left : Money::min($left, Money::abs($e->amount));
            $left = Money::sub($left, $amount);
            $decided = $existing->count() > 1 || \App\Models\PaymentDecision::where('plan_event_id', $e->id)->exists();
            $e->fill(Money::isZero($amount)
                ? ['status' => 'realized', 'days_overdue' => 0]
                : $attrs + ['amount' => Money::neg($amount), 'due_on' => $due->toDateString(), 'expected_on' => $decided ? max($e->expected_on->toDateString(), $today->toDateString()) : $natural]);
            if ($e->isDirty()) {
                $e->save();
                $stats['updated']++;
            }
        }
    }
}
