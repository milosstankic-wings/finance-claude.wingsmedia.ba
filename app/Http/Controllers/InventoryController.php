<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Access\Scope;
use App\Domain\Export\Exporter;
use App\Domain\Inventory\InventoryImport;
use App\Domain\Inventory\StockPosition;
use App\Domain\Money\Money;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\Partner;
use App\Models\StockImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Zalihe: uvoz iz fajla, red za mapiranje uz potvrdu, stanje po lokaciji, starost po seriji, mrtva zaliha i nestašice. */
class InventoryController extends Controller
{
    public function index(Request $request, StockPosition $position, Exporter $exporter): View|StreamedResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::INVENTORY_VIEW), 403);
        $org = $user->organization;
        $scope = Scope::forUser($user);
        $today = Carbon::today('Europe/Sarajevo');
        $filters = ['brand' => $request->query('brand'), 'q' => $request->query('q'), 'location_id' => $request->query('location_id')];
        $data = $position->build($org, $today, $scope->brands, $filters);

        $seesPurchasing = $user->can(Permissions::PURCHASING_VIEW); // avansirano i narudžbe dobavljačima prate pravo na nabavku
        if ($request->filled('export')) {
            $buckets = config('inventory.age_buckets');
            $rows = $data['items']->map(fn ($r) => array_merge([
                'sku' => $r['item']->sku, 'ean' => $r['item']->ean, 'name' => $r['item']->name, 'brand' => $r['item']->brand, 'quantity' => $r['quantity'], 'value' => $r['value'],
                'reserved' => $r['reserved'] ?? 'nepoznato', 'available' => $r['available'] ?? 'nepoznato', 'incoming' => ($r['incoming'] ?? 'nepoznato').($r['incoming_partial'] ? ' + nepoznato' : ''), 'expected_on' => $r['expected_on'],
                'prepaid' => $seesPurchasing ? collect($r['prepaid'])->map(fn ($v, $c) => ($v === null ? 'nepoznato' : Money::round($v)).' '.$c)->implode(' + ') : null,
                'oldest' => $r['oldest'], 'last_sale' => $r['last_sale'], 'days_of_cover' => $r['days_of_cover'], 'estimated' => $r['estimated'] ? 'da' : '',
            ], array_combine(array_keys($buckets), array_values($r['age']))))->all();
            $columns = [['key' => 'sku', 'label' => 'SKU'], ['key' => 'ean', 'label' => 'EAN'], ['key' => 'name', 'label' => 'Naziv'], ['key' => 'brand', 'label' => 'Brend'], ['key' => 'quantity', 'label' => 'Fizičko stanje'], ['key' => 'reserved', 'label' => 'Rezervisano'], ['key' => 'available', 'label' => 'Raspoloživo'], ['key' => 'incoming', 'label' => 'U dolasku'], ['key' => 'expected_on', 'label' => 'Očekivano', 'type' => 'date'], ...($seesPurchasing ? [['key' => 'prepaid', 'label' => 'Avansirano']] : []), ['key' => 'value', 'label' => 'Vrijednost (nabavna)', 'type' => 'money'], ['key' => 'oldest', 'label' => 'Najstarije', 'type' => 'date'], ['key' => 'last_sale', 'label' => 'Posljednja prodaja', 'type' => 'date'], ['key' => 'days_of_cover', 'label' => 'Dana pokrivenosti', 'type' => 'int'], ['key' => 'estimated', 'label' => 'Procjena']];
            foreach ($buckets as $k => $label) {
                $columns[] = ['key' => $k, 'label' => $label.' dana'];
            }

            return $exporter->stream('zalihe', $columns, $rows, (string) $request->query('export'), $user, array_filter($filters));
        }

        return view('inventory.index', $data + [
            'today' => $today,
            'seesPurchasing' => $seesPurchasing,
            'sourceNames' => Partner::where('organization_id', $org->id)->where('is_supplier', true)->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => ['supplier:'.$id => $name]),
            'filters' => $filters,
            'buckets' => config('inventory.age_buckets'),
            'brands' => Item::where('organization_id', $org->id)->whereNotNull('brand')->when($scope->brands !== null, fn ($q) => $q->whereIn('brand', $scope->brands))->distinct()->orderBy('brand')->pluck('brand'),
            'queue' => $user->can(Permissions::INVENTORY_EDIT) ? ItemAlias::with('suggestedItem')->where('organization_id', $org->id)->whereIn('status', [ItemAlias::STATUS_PENDING, ItemAlias::STATUS_SUGGESTED])->withCount('movements')->orderBy('id')->limit(100)->get() : collect(),
            'allItems' => $user->can(Permissions::INVENTORY_EDIT) ? Item::where('organization_id', $org->id)->orderBy('sku')->get(['id', 'sku', 'name']) : collect(),
            'imports' => StockImport::with(['file', 'createdBy'])->where('organization_id', $org->id)->orderByDesc('id')->limit(10)->get(),
            'canEdit' => $user->can(Permissions::INVENTORY_EDIT),
            'deadDays' => (int) config('inventory.dead_stock_days'),
        ]);
    }

    public function import(Request $request, InventoryImport $import): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::INVENTORY_EDIT), 403);
        $data = $request->validate(['file' => 'required|file|max:20480|mimes:csv,txt,xlsx', 'source' => 'required|string|max:60', 'profile' => 'required|in:movements,snapshot,orders']);
        try {
            $result = $import->import($data['file']->getRealPath(), $user->organization, $data['source'], $data['profile'], $user, $data['file']->getClientOriginalName());
        } catch (\Throwable $e) {
            return back()->with('error', 'Uvoz nije uspio: '.$e->getMessage());
        }
        if ($result->status === 'duplicate') {
            return back()->with('error', 'Isti fajl je već uvezen; ništa nije promijenjeno.');
        }

        return back()->with('status', sprintf('Uvezeno %d '.($data['profile'] === 'orders' ? 'stavki narudžbi' : 'kretanja').', preskočeno %d, čeka mapiranje %d.', $result->imported, $result->skipped, $result->unmapped));
    }

    public function map(Request $request, ItemAlias $alias, InventoryImport $import): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::INVENTORY_EDIT), 403);
        abort_unless($alias->organization_id === $user->organization_id, 404);
        $data = $request->validate(['action' => 'required|in:existing,new,ignore', 'item_id' => 'nullable|integer', 'sku' => 'nullable|string|max:80', 'name' => 'nullable|string|max:255', 'brand' => 'nullable|string|max:80', 'reason' => 'nullable|string|max:255']);
        if ($data['action'] === 'ignore') {
            $import->ignoreAlias($alias, $user, $data['reason'] ?? null);

            return back()->with('status', 'Šifra zanemarena.');
        }
        $item = $data['action'] === 'existing' ? Item::where('organization_id', $user->organization_id)->findOrFail($data['item_id'] ?? 0) : null;
        $item = $import->confirmAlias($alias, $item, $user, array_filter(['sku' => $data['sku'] ?? null, 'name' => $data['name'] ?? null, 'brand' => $data['brand'] ?? null]));

        return back()->with('status', 'Šifra '.$alias->external_code.' mapirana na '.$item->sku.' ('.$item->name.'); kretanja i narudžbe s tom šifrom ušli su u stanje.');
    }
}
