<?php

namespace App\Domain\Purchasing;

use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Money\Money;
use App\Models\InvoiceOrderLink;
use App\Models\Organization;
use App\Models\PlanEvent;
use App\Models\PurchaseOrder;
use Illuminate\Support\Carbon;

/**
 * Još nefakturisane narudžbe u planu (codex 4.3): otvorena narudžba ulazi kao vjerovatan odliv po svom rasporedu novca
 * (ili na dan očekivanog prijema), umanjen za ono što je već fakturisano, jer fakture imaju svoje događaje. Nema dupliranja.
 */
class OrderPlanSync
{
    /** @return array{created: int, updated: int, realized: int} */
    public function sync(Organization $organization, Carbon $today): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'realized' => 0];
        foreach (PurchaseOrder::where('organization_id', $organization->id)->get() as $order) {
            $existing = PlanEvent::where('source_type', PurchaseOrder::class)->where('source_id', $order->id)->orderBy('id')->get();
            $remaining = $this->uninvoiced($order);
            $closed = in_array($order->status, [PurchaseOrder::STATUS_CANCELLED, PurchaseOrder::STATUS_RECEIVED], true) || $remaining === null || Money::cmp($remaining, '0') <= 0;
            if ($closed) {
                foreach ($existing as $e) {
                    if ($e->status !== 'realized') {
                        $e->update(['status' => 'realized', 'days_overdue' => 0]);
                        $stats['realized']++;
                    }
                }

                continue;
            }
            $plan = $this->schedule($order, $remaining, $today);
            foreach ($plan as $i => $attrs) {
                $event = $existing->get($i);
                if ($event) {
                    if ($event->status === 'realized') {
                        continue;
                    }
                    $event->fill($attrs);
                    if ($event->isDirty()) {
                        $event->save();
                        $stats['updated']++;
                    }
                } else {
                    PlanEvent::create($attrs + ['organization_id' => $organization->id, 'scenario_id' => null, 'source_type' => PurchaseOrder::class, 'source_id' => $order->id, 'created_by' => null]);
                    $stats['created']++;
                }
            }
            foreach ($existing->slice(count($plan)) as $extra) {
                if ($extra->status !== 'realized') {
                    $extra->update(['status' => 'cancelled']);
                }
            }
        }

        return $stats;
    }

    /** Ukupno narudžbe minus fakture vezane za nju (osim zatvorenih); null kad narudžba nema iznos. */
    public function uninvoiced(PurchaseOrder $order): ?string
    {
        if ($order->total_amount === null) {
            return null;
        }
        $invoiced = '0';
        foreach (InvoiceOrderLink::with('invoice')->where('purchase_order_id', $order->id)->get() as $link) {
            if ($link->invoice && ! in_array($link->invoice->status, InvoiceStatus::CLOSED, true)) {
                $invoiced = Money::add($invoiced, $link->amount ?? $link->invoice->gross_amount);
            }
        }

        return Money::sub((string) $order->total_amount, $invoiced);
    }

    private function schedule(PurchaseOrder $order, string $remaining, Carbon $today): array
    {
        $title = sprintf('Narudžba %s%s', $order->number, $order->brand ? ' ('.$order->brand.')' : '');
        $rows = [];
        $schedule = collect($order->cash_schedule ?? [])->filter(fn ($s) => isset($s['date'], $s['amount']) && ($s['currency'] ?? $order->currency) === $order->currency && Money::cmp((string) $s['amount'], '0') < 0)->values();
        if ($schedule->isEmpty()) {
            $rows[] = [$order->expected_on ?? $today, $remaining, $title];
        } else {
            $total = $schedule->reduce(fn ($c, $s) => Money::add($c, Money::abs((string) $s['amount'])), '0');
            $factor = Money::isZero($total) ? '0' : Money::div($remaining, $total, 8);
            foreach ($schedule as $s) {
                $rows[] = [Carbon::parse($s['date']), Money::round(Money::mul(Money::abs((string) $s['amount']), $factor), 4), $title.': '.($s['label'] ?? '')];
            }
        }
        $out = [];
        foreach ($rows as [$date, $amount, $label]) {
            if (Money::cmp($amount, '0') <= 0) {
                continue;
            }
            $date = Carbon::parse($date)->startOfDay();
            $overdue = $date->lt($today) ? (int) $date->diffInDays($today) : 0;
            $out[] = [
                'kind' => 'order', 'partner_id' => $order->partner_id, 'bank_account_id' => null, 'title' => $label,
                'amount' => Money::neg($amount), 'currency' => $order->currency, 'due_on' => $date->toDateString(), 'expected_on' => ($overdue ? $today : $date)->toDateString(),
                'certainty' => 'expected', 'is_probable' => true, 'status' => $overdue ? 'overdue' : 'planned', 'days_overdue' => $overdue,
                'note' => 'Nefakturisana narudžba; faktura će zamijeniti ovaj dio plana',
            ];
        }

        return $out;
    }
}
