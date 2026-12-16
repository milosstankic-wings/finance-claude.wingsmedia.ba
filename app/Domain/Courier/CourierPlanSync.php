<?php

namespace App\Domain\Courier;

use App\Domain\Money\Money;
use App\Models\CourierShipment;
use App\Models\Organization;
use App\Models\PlanEvent;
use Illuminate\Support\Carbon;

/**
 * Pošiljka s otkupom bez obračuna ulazi u plan kao priliv kurira (neto po prosječnoj proviziji iz istorije; bez istorije bruto uz
 * napomenu), isporučena kao očekivano, poslata kao procjena. Faktura kupca vezana za pošiljku ne ide u plan posebno (jedan lanac,
 * ne četiri priliva). Kad pošiljka uđe u obračun, njen događaj se gasi, a potraživanje od kurira ide kroz redovnu sinhronizaciju faktura.
 */
class CourierPlanSync
{
    /** @return array{created: int, updated: int, cancelled: int, via_courier: list<int>} */
    public function sync(Organization $organization, Carbon $today): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'cancelled' => 0, 'via_courier' => []];
        if (! config('courier.enabled')) {
            // Isključen modul: otkup izlazi iz plana, a fakture kupaca se u plan vraćaju kao obična potraživanja.
            $stats['cancelled'] = PlanEvent::where('organization_id', $organization->id)->where('source_type', CourierShipment::class)->whereNotIn('status', ['cancelled', 'realized'])
                ->update(['status' => 'cancelled', 'note' => 'Modul Kuriri je isključen']);

            return $stats;
        }
        $rate = $this->averageCommissionRate($organization);
        $lead = (int) config('courier.settlement_days', 7) + (int) config('courier.payment_days', 3);
        $shipments = CourierShipment::where('organization_id', $organization->id)->whereNotNull('cod_amount')->where('cod_amount', '>', 0)->get();
        foreach ($shipments as $s) {
            $existing = PlanEvent::where('source_type', CourierShipment::class)->where('source_id', $s->id)->first();
            $active = in_array($s->status, ['shipped', 'delivered', 'unknown'], true) && $s->settlement_id === null && $s->match_status !== 'ignored';
            if (! $active) {
                if ($existing && ! in_array($existing->status, ['cancelled', 'realized'], true)) {
                    $existing->update(['status' => 'cancelled', 'note' => $s->settlement_id ? 'U obračunu kurira '.$s->settlement->number : 'Pošiljka '.(CourierShipment::STATUSES[$s->status] ?? $s->status)]);
                    $stats['cancelled']++;
                }

                continue;
            }
            if ($s->invoice_id) {
                $stats['via_courier'][] = $s->invoice_id;
            }
            $base = $s->delivered_on ?? $s->shipped_on ?? $today;
            $expected = $base->copy()->addDays($lead);
            $expected = $expected->lt($today) ? $today->copy() : $expected;
            $amount = $rate !== null ? Money::round(Money::mul((string) $s->cod_amount, Money::sub('1', $rate))) : (string) $s->cod_amount;
            $attrs = [
                'kind' => 'courier', 'partner_id' => $s->partner_id, 'bank_account_id' => null,
                'title' => sprintf('Otkup %s, pošiljka %s', $s->recipient_name ?: 'kupac', $s->shipment_number),
                'amount' => $amount, 'currency' => $s->currency, 'due_on' => null, 'expected_on' => $expected->toDateString(),
                'certainty' => $s->status === 'delivered' ? 'expected' : 'estimated', 'is_probable' => $s->status !== 'delivered',
                'status' => 'planned', 'days_overdue' => 0,
                'note' => $rate === null ? 'Provizija kurira nepoznata: iznos je bruto otkup' : sprintf('Neto po prosječnoj proviziji %s%%', Money::round(Money::mul($rate, '100'), 1)),
            ];
            if ($existing) {
                if ($existing->status === 'realized' && $existing->realized_transaction_id !== null) {
                    continue;
                }
                $existing->fill($attrs);
                if ($existing->isDirty()) {
                    $existing->save();
                    $stats['updated']++;
                }
            } else {
                PlanEvent::create($attrs + ['organization_id' => $organization->id, 'scenario_id' => null, 'source_type' => CourierShipment::class, 'source_id' => $s->id, 'created_by' => null]);
                $stats['created']++;
            }
        }

        return $stats;
    }

    /** Prosječna stopa provizije iz obračuna; null dok nema bar 10 obračunatih pošiljki. */
    public function averageCommissionRate(Organization $organization): ?string
    {
        $h = CourierShipment::where('organization_id', $organization->id)->whereNotNull('commission_amount')->whereNotNull('settled_amount')->where('settled_amount', '>', 0)
            ->selectRaw('sum(commission_amount) as fee, sum(settled_amount) as col, count(*) as n')->first();
        if (! $h || (int) $h->n < 10 || Money::cmp((string) $h->col, '0') <= 0) {
            return null;
        }

        return Money::div((string) $h->fee, (string) $h->col, 6);
    }
}
