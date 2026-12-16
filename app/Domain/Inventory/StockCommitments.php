<?php

namespace App\Domain\Inventory;

use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Money\Money;
use App\Models\Allocation;
use App\Models\ItemAlias;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrder;
use App\Models\StockImport;
use App\Models\StockMovement;

/**
 * Rezervisano, u dolasku i avansirano (codex 5), bez dupliranja s fizičkim stanjem:
 * - rezervisano = otvorene narudžbe kupaca − već otpremljeno (po fajlu ili po prodaji u kretanjima s istim brojem narudžbe);
 * - u dolasku = naručeno od dobavljača − primljeno po stavci, samo za otvorene narudžbe;
 * - avansirano = plaćeno na fakture vezane za narudžbu − vrijednost primljene robe, raspoređeno po vrijednosti stavki koje nisu
 *   stigle. To je novac vezan za robu u dolasku, ne dodatna količina.
 * Nepoznato ostaje null: nema uvezenih narudžbi kupaca, narudžba nema stavke ili iznos nije moguće rasporediti.
 */
class StockCommitments
{
    /**
     * @return array{reserved: ?array<int, string>, reserved_info: array, incoming: array, prepaid: array<int, array<string, ?string>>, orders_without_lines: \Illuminate\Support\Collection, unmapped_order_lines: int}
     */
    public function build(Organization $organization): array
    {
        return $this->reserved($organization) + $this->incoming($organization);
    }

    private function reserved(Organization $organization): array
    {
        $imports = StockImport::where('organization_id', $organization->id)->where('profile', 'orders')->whereIn('status', ['done', 'duplicate'])->orderBy('id')->get(); // ponovljen isti fajl potvrđuje da se ništa nije promijenilo
        $info = ['sources' => $imports->groupBy('source')->map(fn ($g) => $g->last()->created_at)->all(), 'open_orders' => 0, 'unknown_status' => 0, 'unmapped_lines' => 0];
        if ($imports->isEmpty()) {
            return ['reserved' => null, 'reserved_info' => $info];
        }
        $orders = SalesOrder::with('lines.alias')->where('organization_id', $organization->id)->whereIn('status', SalesOrder::RESERVING)->orderBy('id')->get();
        $info['open_orders'] = $orders->count();
        $info['unknown_status'] = $orders->where('status', SalesOrder::STATUS_UNKNOWN)->count();

        // Prodaja koja je već umanjila fizičko stanje, po broju narudžbe i artiklu.
        $sold = [];
        foreach ($orders->pluck('number')->unique()->chunk(500) as $numbers) {
            foreach (StockMovement::where('organization_id', $organization->id)->where('kind', 'sale')->whereNotNull('item_id')->whereIn('reference', $numbers->values()->all())->get() as $m) {
                $key = $m->reference.'|'.$m->item_id;
                $sold[$key] = bcadd($sold[$key] ?? '0', Money::abs((string) $m->quantity), 3);
            }
        }
        $reserved = [];
        foreach ($orders as $order) {
            foreach ($order->lines as $line) {
                $itemId = $line->alias?->item_id;
                if ($itemId === null) {
                    $info['unmapped_lines'] += $line->alias?->status === ItemAlias::STATUS_IGNORED ? 0 : 1;

                    continue;
                }
                $key = $order->number.'|'.$itemId;
                $bySales = Money::min($sold[$key] ?? '0', (string) $line->quantity);
                if (isset($sold[$key])) {
                    $sold[$key] = bcsub($sold[$key], $bySales, 3); // ista prodaja ne gasi dvije stavke
                }
                $left = bcsub((string) $line->quantity, Money::max((string) $line->shipped_quantity, $bySales), 3);
                if (bccomp($left, '0', 3) > 0) {
                    $reserved[$itemId] = bcadd($reserved[$itemId] ?? '0', $left, 3);
                }
            }
        }

        return ['reserved' => $reserved, 'reserved_info' => $info];
    }

    private function incoming(Organization $organization): array
    {
        $orders = PurchaseOrder::with(['lines.alias', 'lines.receiptLines', 'receipts', 'invoiceLinks.invoice'])->where('organization_id', $organization->id)
            ->whereIn('status', [PurchaseOrder::STATUS_OPEN, PurchaseOrder::STATUS_PARTIALLY_RECEIVED])->get();
        $incoming = [];
        $prepaid = [];
        $unmapped = 0;
        foreach ($orders as $order) {
            $shares = $this->prepaidByLine($order);
            foreach ($order->lines as $line) {
                $left = $line->outstandingQuantity();
                if (bccomp($left, '0', 3) <= 0) {
                    continue;
                }
                $itemId = $line->resolvedItemId();
                if ($itemId === null) {
                    $unmapped += $line->alias?->status === ItemAlias::STATUS_IGNORED ? 0 : 1;

                    continue;
                }
                $incoming[$itemId] ??= ['quantity' => '0.000', 'expected_on' => null];
                $incoming[$itemId]['quantity'] = bcadd($incoming[$itemId]['quantity'], $left, 3);
                $expected = $order->expected_on;
                if ($expected && ($incoming[$itemId]['expected_on'] === null || $expected->lt($incoming[$itemId]['expected_on']))) {
                    $incoming[$itemId]['expected_on'] = $expected;
                }
                // Jedan nepoznat dio čini zbir u toj valuti nepoznatim.
                $prepaid[$itemId] ??= [];
                $share = $shares[$line->id];
                $known = ! array_key_exists($order->currency, $prepaid[$itemId]) || $prepaid[$itemId][$order->currency] !== null;
                if ($share === null) {
                    $prepaid[$itemId][$order->currency] = null;
                } elseif ($known && Money::cmp($share, '0') > 0) {
                    $prepaid[$itemId][$order->currency] = Money::add($prepaid[$itemId][$order->currency] ?? '0', $share);
                }
            }
        }

        return ['incoming' => $incoming, 'prepaid' => $prepaid, 'orders_without_lines' => $orders->filter(fn ($o) => $o->lines->isEmpty())->values(), 'unmapped_order_lines' => $unmapped];
    }

    /** Plaćeno, a nije stiglo, u valuti narudžbe. Null kad je plaćena faktura u drugoj valuti ili prijem nema iznos (ne preračunava se). */
    public function prepaid(PurchaseOrder $order): ?string
    {
        $paid = '0';
        $linkedIds = $order->invoiceLinks->pluck('invoice_id')->all();
        foreach ($order->invoiceLinks as $link) {
            $invoice = $link->invoice;
            if ($invoice === null || in_array($invoice->status, InvoiceStatus::CLOSED, true)) {
                continue;
            }
            // Avans primijenjen na konačnu fakturu broji se ovdje samo ako predračun nije i sam vezan za narudžbu, inače bi isti novac ušao dvaput.
            $advances = Allocation::where('invoice_id', $invoice->id)->where('type', Allocation::TYPE_ADVANCE_APPLIED)->get()
                ->reject(fn ($a) => in_array($a->counter_invoice_id, $linkedIds, true))->reduce(fn ($c, $a) => Money::add($c, $a->amount), '0');
            $amount = Money::add(OpenAmount::paid($invoice), $advances);
            if (Money::cmp($amount, '0') <= 0) {
                continue;
            }
            if ($invoice->currency !== $order->currency) {
                return null;
            }
            $gross = (string) $invoice->gross_amount;
            if ($link->amount !== null && Money::cmp($link->amount, $gross) < 0) {
                $amount = Money::div(Money::mul($amount, $link->amount), $gross, 4); // samo dio fakture vezan za ovu narudžbu
            }
            $paid = Money::add($paid, $amount);
        }
        if (Money::cmp($paid, '0') <= 0) {
            return '0.0000';
        }
        if ($order->receipts->contains(fn ($r) => $r->total_amount === null)) {
            return null;
        }

        return Money::max('0', Money::sub($paid, $order->receipts->reduce(fn ($c, $r) => Money::add($c, $r->total_amount), '0')));
    }

    /** @return array<int, ?string> ID stavke koja nije stigla → avansirani iznos; posljednja nosi ostatak zaokruživanja */
    private function prepaidByLine(PurchaseOrder $order): array
    {
        $open = $order->lines->filter(fn (PurchaseOrderLine $l) => bccomp($l->outstandingQuantity(), '0', 3) > 0)->values();
        $total = $this->prepaid($order);
        if ($total !== null && Money::isZero($total)) {
            return $open->mapWithKeys(fn ($l) => [$l->id => '0'])->all();
        }
        $values = $open->mapWithKeys(fn ($l) => [$l->id => $l->unit_price === null ? null : Money::mul($l->outstandingQuantity(), (string) $l->unit_price)])->all();
        $sum = Money::add(...array_values($values));
        if ($total === null || in_array(null, $values, true) || Money::isZero($sum)) {
            return array_map(fn () => null, $values);
        }
        $out = [];
        $left = $total;
        $lastId = array_key_last($values);
        foreach ($values as $id => $value) {
            $out[$id] = $id === $lastId ? $left : Money::round(Money::div(Money::mul($total, $value), $sum, 8));
            $left = Money::sub($left, $out[$id]);
        }

        return $out;
    }
}
