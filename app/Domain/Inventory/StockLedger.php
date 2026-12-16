<?php

namespace App\Domain\Inventory;

use App\Domain\Money\Money;
use App\Models\Item;
use App\Models\StockLot;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Serije (lotovi) iz kretanja: prijem otvara seriju s datumom prijema; izlaz troši najstarije (FIFO procjena kad izvor
 * nema serije); interni transfer prenosi seriju na novu lokaciju sa starim datumom (ne podmlađuje robu); usklađenje
 * naviše otvara procijenjenu seriju. Primjenjuje se samo jednom po kretanju (applied).
 */
class StockLedger
{
    /** Primijeni sva neprimijenjena kretanja artikla, po datumu pa ID-u. */
    public function applyItem(Item $item): int
    {
        $pending = StockMovement::where('item_id', $item->id)->where('applied', false)->orderBy('moved_on')->orderBy('id')->get();
        $n = 0;
        foreach ($pending as $m) {
            DB::transaction(function () use ($m, $item) {
                $this->apply($m, $item);
                $m->forceFill(['applied' => true])->save();
            });
            $n++;
        }

        return $n;
    }

    private function apply(StockMovement $m, Item $item): void
    {
        $qty = (string) $m->quantity;
        if (Money::cmp($qty, '0') > 0) {
            if ($m->kind === 'transfer_in') {
                $this->transferIn($m, $item);

                return;
            }
            StockLot::create([
                'organization_id' => $m->organization_id, 'item_id' => $item->id, 'location_id' => $m->location_id, 'received_on' => $m->moved_on->toDateString(),
                'quantity_in' => $qty, 'quantity_left' => $qty, 'unit_cost' => $m->unit_cost ?? ($m->kind === 'return' ? null : $item->last_cost), 'currency' => $m->currency ?? $item->cost_currency,
                'estimated' => in_array($m->kind, ['adjustment', 'opening', 'return'], true), 'movement_id' => $m->id,
            ]);
            if ($m->kind === 'receipt' && $m->unit_cost !== null) {
                $item->forceFill(['last_cost' => $m->unit_cost, 'cost_currency' => $m->currency ?? $item->cost_currency])->save();
            }

            return;
        }
        $this->consume($m, $item, Money::abs($qty));
    }

    /** Troši najstarije serije na lokaciji; ako nema dovoljno, ostatak ide u „negativnu“ procijenjenu seriju (nepotpuni brojevi). */
    private function consume(StockMovement $m, Item $item, string $needed): void
    {
        $lots = StockLot::where('item_id', $item->id)->where('location_id', $m->location_id)->where('quantity_left', '>', 0)->orderBy('received_on')->orderBy('id')->lockForUpdate()->get();
        foreach ($lots as $lot) {
            if (Money::cmp($needed, '0') <= 0) {
                break;
            }
            $take = Money::min((string) $lot->quantity_left, $needed);
            $lot->quantity_left = Money::sub((string) $lot->quantity_left, $take);
            $lot->save();
            $needed = Money::sub($needed, $take);
            if ($m->kind === 'transfer_out') {
                $m->forceFill(['reference' => $m->reference])->save();
                $this->pendingTransfers[$m->id][] = ['lot' => $lot, 'qty' => $take];
            }
        }
        if (Money::cmp($needed, '0') > 0) {
            StockLot::create([
                'organization_id' => $m->organization_id, 'item_id' => $item->id, 'location_id' => $m->location_id, 'received_on' => $m->moved_on->toDateString(),
                'quantity_in' => '0', 'quantity_left' => Money::neg($needed), 'unit_cost' => $item->last_cost, 'currency' => $item->cost_currency, 'estimated' => true, 'movement_id' => $m->id,
            ]);
        }
    }

    /** @var array<int, list<array{lot: StockLot, qty: string}>> */
    private array $pendingTransfers = [];

    /** Ulaz transfera: traži upareni izlaz (ista referenca, isti artikal, isti dan) i prenosi serije sa starim datumom. */
    private function transferIn(StockMovement $m, Item $item): void
    {
        $out = StockMovement::where('item_id', $item->id)->where('kind', 'transfer_out')->where('reference', $m->reference)->whereDate('moved_on', $m->moved_on->toDateString())->where('id', '!=', $m->id)->first();
        $parts = $out ? ($this->pendingTransfers[$out->id] ?? $this->reconstructTransfer($out)) : [];
        $remaining = (string) $m->quantity;
        foreach ($parts as $p) {
            $take = Money::min($p['qty'], $remaining);
            if (Money::cmp($take, '0') <= 0) {
                continue;
            }
            StockLot::create([
                'organization_id' => $m->organization_id, 'item_id' => $item->id, 'location_id' => $m->location_id, 'received_on' => $p['lot']->received_on->toDateString(),
                'quantity_in' => $take, 'quantity_left' => $take, 'unit_cost' => $p['lot']->unit_cost, 'currency' => $p['lot']->currency, 'estimated' => (bool) $p['lot']->estimated, 'origin_lot_id' => $p['lot']->id, 'movement_id' => $m->id,
            ]);
            $remaining = Money::sub($remaining, $take);
        }
        if (Money::cmp($remaining, '0') > 0) {
            // Nema uparenog izlaza: ulaz bez porijekla, datum je datum transfera i označen je kao procjena.
            StockLot::create([
                'organization_id' => $m->organization_id, 'item_id' => $item->id, 'location_id' => $m->location_id, 'received_on' => $m->moved_on->toDateString(),
                'quantity_in' => $remaining, 'quantity_left' => $remaining, 'unit_cost' => $item->last_cost, 'currency' => $item->cost_currency, 'estimated' => true, 'movement_id' => $m->id,
            ]);
        }
        unset($this->pendingTransfers[$out?->id ?? 0]);
    }

    /** Izlaz primijenjen ranije (druga sesija): rekonstruiši koje serije je trošio preko lotova s tim movement_id-em nije moguće, pa uzmi najstarije na izvornoj lokaciji u trenutku izlaza. */
    private function reconstructTransfer(StockMovement $out): array
    {
        $lots = StockLot::where('item_id', $out->item_id)->where('location_id', $out->location_id)->orderBy('received_on')->orderBy('id')->get();
        $needed = Money::abs((string) $out->quantity);
        $parts = [];
        foreach ($lots as $lot) {
            if (Money::cmp($needed, '0') <= 0) {
                break;
            }
            $take = Money::min((string) $lot->quantity_in, $needed);
            if (Money::cmp($take, '0') <= 0) {
                continue;
            }
            $parts[] = ['lot' => $lot, 'qty' => $take];
            $needed = Money::sub($needed, $take);
        }

        return $parts;
    }
}
