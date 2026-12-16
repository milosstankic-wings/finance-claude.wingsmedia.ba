<?php

namespace App\Domain\Inventory;

use App\Domain\Money\Money;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\Organization;
use App\Models\StockLot;
use App\Models\StockMovement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Stanje i starost zaliha (codex 5). Fizičko = zbir kretanja; raspoloživo = fizičko − rezervisano; rezervisano, u dolasku i
 * avansirano dolaze iz StockCommitments i ostaju null kad nema izvora (nedostupno nije nula).
 * Starost po seriji (datum prvog prijema, preostala količina), vrijednost po nabavnoj; procjena označena.
 */
class StockPosition
{
    public function __construct(private readonly StockCommitments $commitments) {}

    public static function bucket(Carbon $receivedOn, Carbon $today): string
    {
        $days = (int) $receivedOn->diffInDays($today);

        return match (true) {
            $days <= 30 => 'd0_30', $days <= 90 => 'd31_90', $days <= 180 => 'd91_180', $days <= 365 => 'd181_365', $days <= 730 => 'd366_730', default => 'd730p',
        };
    }

    /**
     * @param  list<string>|null  $brands  null = svi
     * @return array{items: Collection, aging: array, totals: array, dead: Collection, shortages: Collection, unmapped: int, locations: Collection}
     */
    public function build(Organization $organization, Carbon $today, ?array $brands = null, array $filters = []): array
    {
        $buckets = array_keys(config('inventory.age_buckets'));
        $items = Item::where('organization_id', $organization->id)->where('is_active', true)
            ->when($brands !== null, fn ($q) => $q->whereIn('brand', $brands))
            ->when(! empty($filters['brand']), fn ($q) => $q->where('brand', $filters['brand']))
            ->when(! empty($filters['q']), fn ($q) => $q->where(fn ($w) => $w->where('sku', 'like', '%'.$filters['q'].'%')->orWhere('name', 'like', '%'.$filters['q'].'%')->orWhere('ean', 'like', '%'.$filters['q'].'%')))
            ->orderBy('brand')->orderBy('sku')->get();
        $ids = $items->pluck('id')->all();

        $lots = StockLot::whereIn('item_id', $ids)->where('quantity_left', '!=', 0)
            ->when(! empty($filters['location_id']), fn ($q) => $q->where('location_id', (int) $filters['location_id']))->get()->groupBy('item_id');
        $physical = StockMovement::whereIn('item_id', $ids)->when(! empty($filters['location_id']), fn ($q) => $q->where('location_id', (int) $filters['location_id']))
            ->selectRaw('item_id, location_id, sum(quantity) as qty')->groupBy('item_id', 'location_id')->get()->groupBy('item_id');
        $lastSale = StockMovement::whereIn('item_id', $ids)->where('kind', 'sale')->selectRaw('item_id, max(moved_on) as last_sale')->groupBy('item_id')->pluck('last_sale', 'item_id');
        $recentSales = StockMovement::whereIn('item_id', $ids)->where('kind', 'sale')->whereDate('moved_on', '>=', $today->copy()->subDays((int) config('inventory.shortage_days', 30))->toDateString())
            ->selectRaw('item_id, sum(quantity) as qty')->groupBy('item_id')->pluck('qty', 'item_id');
        $sales90 = StockMovement::whereIn('item_id', $ids)->where('kind', 'sale')->whereDate('moved_on', '>=', $today->copy()->subDays(90)->toDateString())
            ->selectRaw('item_id, sum(quantity) as qty')->groupBy('item_id')->pluck('qty', 'item_id');

        $commit = $this->commitments->build($organization);
        $oneLocation = ! empty($filters['location_id']); // rezervacija nema lokaciju, pa se po lokaciji ne zna
        $aging = [];
        $totals = ['oversold_items' => 0, 'quantity' => '0', 'value' => '0', 'value_unknown_items' => 0, 'estimated_lots' => 0, 'negative_items' => 0];
        $deadDays = (int) config('inventory.dead_stock_days', 180);
        $rows = $items->map(function (Item $item) use ($lots, $physical, $lastSale, $recentSales, $sales90, $today, $buckets, &$aging, &$totals, $deadDays, $commit, $oneLocation) {
            $qty = '0';
            $byLocation = [];
            foreach ($physical->get($item->id, collect()) as $p) {
                $byLocation[$p->location_id] = bcadd((string) $p->qty, '0', 3);
                $qty = Money::add($qty, (string) $p->qty);
            }
            $qty = bcadd($qty, '0', 3);
            $age = array_fill_keys($buckets, '0');
            $value = '0';
            $valueUnknown = false;
            $estimated = false;
            $oldest = null;
            foreach ($lots->get($item->id, collect()) as $lot) {
                if (Money::cmp((string) $lot->quantity_left, '0') <= 0) {
                    continue;
                }
                $b = self::bucket($lot->received_on, $today);
                $age[$b] = Money::add($age[$b], (string) $lot->quantity_left);
                if ($lot->unit_cost === null) {
                    $valueUnknown = true;
                } else {
                    $value = Money::add($value, Money::mul((string) $lot->quantity_left, (string) $lot->unit_cost));
                }
                $estimated = $estimated || $lot->estimated;
                $oldest = $oldest === null || $lot->received_on->lt($oldest) ? $lot->received_on : $oldest;
            }
            $age = array_map(fn ($v) => bcadd($v, '0', 3), $age);
            $brand = $item->brand ?? 'nepoznat brend';
            $aging[$brand] ??= array_fill_keys($buckets, '0') + ['value' => '0', 'items' => 0];
            foreach ($buckets as $b) {
                $aging[$brand][$b] = Money::add($aging[$brand][$b], $age[$b]);
            }
            $aging[$brand]['value'] = Money::add($aging[$brand]['value'], $value);
            $aging[$brand]['items']++;
            $totals['quantity'] = Money::add($totals['quantity'], Money::max('0', $qty));
            $totals['value'] = Money::add($totals['value'], $value);
            if ($valueUnknown) {
                $totals['value_unknown_items']++;
            }
            if ($estimated) {
                $totals['estimated_lots']++;
            }
            if (Money::cmp($qty, '0') < 0) {
                $totals['negative_items']++;
            }
            $last = $lastSale->get($item->id);
            $daysNoSale = $last ? (int) Carbon::parse($last)->diffInDays($today) : null;
            $daily90 = Money::div(Money::abs((string) ($sales90->get($item->id) ?? '0')), '90', 6);

            $reserved = $commit['reserved'] === null || $oneLocation ? null : ($commit['reserved'][$item->id] ?? '0.000');
            $available = $reserved === null ? null : bcsub($qty, $reserved, 3);
            if ($available !== null && Money::cmp($reserved, '0') > 0 && Money::cmp($available, '0') < 0) {
                $totals['oversold_items']++;
            }
            // Otvorena narudžba bez stavki, istog ili nepoznatog brenda: dolazak ovog artikla se ne zna, pa nije nula.
            $incomingUnknown = $commit['orders_without_lines']->contains(fn ($o) => $o->brand === null || $item->brand === null || mb_strtolower($o->brand) === mb_strtolower($item->brand));
            $incoming = $commit['incoming'][$item->id] ?? null;

            return [
                'reserved' => $reserved, 'available' => $available, 'incoming' => $incoming['quantity'] ?? ($incomingUnknown ? null : '0.000'), 'incoming_partial' => $incoming !== null && $incomingUnknown,
                'expected_on' => $incoming['expected_on'] ?? null, 'prepaid' => $commit['prepaid'][$item->id] ?? [],
                'item' => $item, 'quantity' => $qty, 'by_location' => $byLocation, 'age' => $age, 'value' => $valueUnknown ? null : Money::round($value), 'value_partial' => $valueUnknown && ! Money::isZero($value) ? Money::round($value) : null,
                'estimated' => $estimated, 'oldest' => $oldest, 'last_sale' => $last ? Carbon::parse($last) : null, 'days_no_sale' => $daysNoSale,
                'dead' => Money::cmp($qty, '0') > 0 && ($daysNoSale === null ? ($oldest !== null && (int) $oldest->diffInDays($today) > $deadDays) : $daysNoSale > $deadDays),
                'shortage' => Money::cmp($qty, '0') <= 0 && Money::cmp(Money::abs((string) ($recentSales->get($item->id) ?? '0')), '0') > 0,
                'daily_sales_90' => $daily90,
                'lost_sales_estimate' => Money::cmp($qty, '0') <= 0 && Money::cmp($daily90, '0') > 0 && $last ? Money::round(Money::mul($daily90, (string) max(0, (int) Carbon::parse($last)->diffInDays($today))), 1) : null,
                'days_of_cover' => Money::cmp($daily90, '0') > 0 && Money::cmp($qty, '0') > 0 ? (int) floor((float) Money::div($qty, $daily90, 4)) : null,
            ];
        });
        foreach ($aging as &$row) {
            foreach ($buckets as $b) {
                $row[$b] = bcadd($row[$b], '0', 3);
            }
        }
        unset($row);
        ksort($aging);
        $unmapped = ItemAlias::where('organization_id', $organization->id)->whereIn('status', [ItemAlias::STATUS_PENDING, ItemAlias::STATUS_SUGGESTED])->count();

        return [
            'items' => $rows, 'aging' => $aging, 'totals' => $totals,
            'dead' => $rows->filter(fn ($r) => $r['dead'])->sortByDesc(fn ($r) => $r['value'] ?? '0')->values(),
            'shortages' => $rows->filter(fn ($r) => $r['shortage'])->values(),
            'unmapped' => $unmapped, 'commitments' => $commit,
            'locations' => \App\Models\StockLocation::where('organization_id', $organization->id)->orderBy('name')->get(),
        ];
    }
}
