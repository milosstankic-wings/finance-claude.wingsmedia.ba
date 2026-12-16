<?php

namespace App\Domain\Inventory;

use App\Domain\Audit\Audit;
use App\Domain\Money\Money;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\StockImport;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Uvoz zaliha iz fajla (Komoran, Sync, webshop). Idempotentno: isti fajl (hash) se ne uvozi dvaput, isti red (hash) ne pravi
 * drugo kretanje. Spoljna šifra se mapira na artikal uz potvrdu: tačno poklapanje SKU/EAN daje prijedlog, ne tiho mapiranje.
 * Profil „orders“: narudžbe kupaca kao rezervacije, bez uticaja na fizičko stanje.
 * Profil „movements“: svaki red je kretanje. Profil „snapshot“: red je stanje na dan, razlika prema izračunatom stanju ulazi kao usklađenje.
 */
class InventoryImport
{
    public function __construct(private readonly SpreadsheetReader $reader, private readonly StockLedger $ledger, private readonly Audit $audit) {}

    public function import(string $path, Organization $organization, string $source, string $profile, ?User $user, ?string $originalName = null): StockImport
    {
        $source = Str::of($source)->lower()->replaceMatches('/[^a-z0-9:_-]+/', '-')->trim('-')->toString() ?: 'file';
        $sha = hash_file('sha256', $path);
        $file = StoredFile::where('organization_id', $organization->id)->where('sha256', $sha)->first();
        // Narudžbe su stanje, ne događaji: ako je u međuvremenu uvezen drugi fajl, povratak na stari sadržaj je stvarna promjena.
        $duplicate = $file && ($profile === 'orders'
            ? StockImport::where('organization_id', $organization->id)->where('source', $source)->where('profile', 'orders')->where('status', 'done')->latest('id')->value('file_id') === $file->id
            : StockImport::where('file_id', $file->id)->where('status', 'done')->exists());
        if ($duplicate) {
            return StockImport::create(['organization_id' => $organization->id, 'file_id' => $file->id, 'source' => $source, 'profile' => $profile, 'status' => 'duplicate', 'created_by' => $user?->id]);
        }
        $file ??= $this->store($path, $organization, $user, $sha, $originalName);
        $import = StockImport::create(['organization_id' => $organization->id, 'file_id' => $file->id, 'source' => $source, 'profile' => $profile, 'status' => 'done', 'created_by' => $user?->id]);

        try {
            $data = $this->reader->read($path);
            $map = $this->columnMap($data['headers']);
            if (! isset($map['sku']) || ! isset($map['quantity'])) {
                throw new RuntimeException('Fajl mora imati kolonu šifre (SKU) i količine. Prepoznate kolone: '.implode(', ', array_keys($map)));
            }
            if ($profile === 'orders') {
                $stats = $this->importOrders($data['rows'], $map, $organization, $source, $import);
                $import->forceFill($stats + ['row_count' => count($data['rows'])])->save();
                $this->audit->record('inventory.import', $import, null, $stats + ['source' => $source, 'profile' => $profile], null, $user?->id);

                return $import;
            }
            $stats = ['imported' => 0, 'skipped' => 0, 'unmapped' => 0];
            $touched = [];
            foreach ($data['rows'] as $i => $row) {
                $r = $this->normalizeRow($row, $map);
                if ($r['sku'] === '' || $r['quantity'] === null) {
                    $stats['skipped']++;

                    continue;
                }
                $alias = $this->resolveAlias($organization, $source, $r);
                $location = $this->location($organization, $r['location'] ?: 'glavni');
                $rows = $profile === 'snapshot' ? $this->snapshotRows($organization, $alias, $location, $r) : $this->movementRows($r, $location, $organization);
                foreach ($rows as $k => $mv) {
                    $ref = $this->rowRef($file, $i, $k, $r);
                    if (StockMovement::where('organization_id', $organization->id)->where('source', $source)->where('source_ref', $ref)->exists()) {
                        $stats['skipped']++;

                        continue;
                    }
                    StockMovement::create($mv + [
                        'organization_id' => $organization->id, 'item_alias_id' => $alias->id, 'item_id' => $alias->item_id,
                        'source' => $source, 'source_ref' => $ref, 'stock_import_id' => $import->id, 'applied' => false,
                    ]);
                    $stats['imported']++;
                    if ($alias->item_id) {
                        $touched[$alias->item_id] = true;
                    } else {
                        $stats['unmapped']++;
                    }
                }
            }
            foreach (array_keys($touched) as $itemId) {
                $this->ledger->applyItem(Item::findOrFail($itemId));
            }
            $import->forceFill($stats + ['row_count' => count($data['rows'])])->save();
            $this->audit->record('inventory.import', $import, null, $stats + ['source' => $source, 'profile' => $profile], null, $user?->id);
        } catch (\Throwable $e) {
            $import->forceFill(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 490)])->save();
            throw $e;
        }

        return $import;
    }

    /** Potvrda mapiranja: alias → artikal (postojeći ili novi iz podataka aliasa); kretanja dobijaju artikal i ulaze u serije. */
    public function confirmAlias(ItemAlias $alias, ?Item $item, User $by, array $newItem = []): Item
    {
        if ($item === null) {
            $raw = $alias->raw ?? [];
            $sku = $newItem['sku'] ?? $raw['sku'] ?? $alias->external_code;
            $item = Item::where('organization_id', $alias->organization_id)->where('sku', $sku)->first()
                ?? Item::create([
                    'organization_id' => $alias->organization_id, 'sku' => $sku, 'ean' => $newItem['ean'] ?? ($raw['ean'] ?: null), 'name' => $newItem['name'] ?? ($raw['name'] ?: $alias->external_name ?: $sku),
                    'brand' => $newItem['brand'] ?? ($raw['brand'] ?: null), 'variant' => $raw['variant'] ?: null, 'color' => $raw['color'] ?: null, 'size' => $raw['size'] ?: null,
                    'collection' => $raw['collection'] ?: null, 'season' => $raw['season'] ?: null, 'category' => $raw['category'] ?: null, 'created_by' => $by->id,
                ]);
        }
        $alias->forceFill(['item_id' => $item->id, 'status' => ItemAlias::STATUS_MAPPED, 'confirmed_by' => $by->id, 'confirmed_at' => now()])->save();
        StockMovement::where('item_alias_id', $alias->id)->whereNull('item_id')->update(['item_id' => $item->id]);
        $this->ledger->applyItem($item);
        $this->audit->record('inventory.alias.mapped', $alias, null, ['source' => $alias->source, 'external_code' => $alias->external_code, 'item_id' => $item->id], null, $by->id);

        return $item;
    }

    public function ignoreAlias(ItemAlias $alias, User $by, ?string $reason = null): void
    {
        $alias->forceFill(['status' => ItemAlias::STATUS_IGNORED, 'confirmed_by' => $by->id, 'confirmed_at' => now()])->save();
        $this->audit->record('inventory.alias.ignored', $alias, null, ['source' => $alias->source, 'external_code' => $alias->external_code], $reason, $by->id);
    }

    /**
     * Narudžbe kupaca: broj + šifra je jedna stavka (više redova se sabira). Noviji fajl zamjenjuje količine i status iste narudžbe;
     * stavka koje više nema u narudžbi ide na nulu, ne briše se.
     */
    private function importOrders(array $rows, array $map, Organization $organization, string $source, StockImport $import): array
    {
        if (! isset($map['reference'])) {
            throw new RuntimeException('Fajl s narudžbama kupaca mora imati kolonu s brojem narudžbe.');
        }
        $stats = ['imported' => 0, 'skipped' => 0, 'unmapped' => 0];
        $orders = [];
        foreach ($rows as $row) {
            $r = $this->normalizeRow($row, $map);
            if ($r['reference'] === '' || $r['sku'] === '' || $r['quantity'] === null || Money::cmp($r['quantity'], '0') < 0) {
                $stats['skipped']++;

                continue;
            }
            $orders[$r['reference']][] = $r;
        }
        DB::transaction(function () use ($orders, $organization, $source, $import, &$stats) {
            foreach ($orders as $number => $lines) {
                $first = $lines[0];
                $order = SalesOrder::updateOrCreate(
                    ['organization_id' => $organization->id, 'source' => $source, 'number' => (string) $number],
                    ['ordered_on' => $first['date'], 'channel' => $first['channel'] ?: null, 'status' => $this->orderStatus($first['status']), 'source_status' => Str::limit($first['status'], 75) ?: null, 'stock_import_id' => $import->id],
                );
                $byAlias = [];
                foreach ($lines as $r) {
                    $alias = $this->resolveAlias($organization, $source, $r);
                    $byAlias[$alias->id] ??= ['mapped' => $alias->item_id !== null, 'quantity' => '0', 'shipped' => '0'];
                    $byAlias[$alias->id]['quantity'] = bcadd($byAlias[$alias->id]['quantity'], $r['quantity'], 3);
                    $byAlias[$alias->id]['shipped'] = bcadd($byAlias[$alias->id]['shipped'], $r['shipped'] ?? '0', 3);
                }
                foreach ($byAlias as $aliasId => $l) {
                    SalesOrderLine::updateOrCreate(['sales_order_id' => $order->id, 'item_alias_id' => $aliasId], ['quantity' => $l['quantity'], 'shipped_quantity' => $l['shipped']]);
                    $stats['imported']++;
                    $stats['unmapped'] += $l['mapped'] ? 0 : 1;
                }
                SalesOrderLine::where('sales_order_id', $order->id)->whereNotIn('item_alias_id', array_keys($byAlias))->update(['quantity' => 0]);
            }
        });

        return $stats;
    }

    /** Prazan status = otvorena; neprepoznat ostaje „unknown“ i prijavljuje se, ne pretpostavlja se da je otpremljeno. */
    private function orderStatus(string $value): string
    {
        $v = SpreadsheetReader::normalize($value);
        if ($v === '') {
            return SalesOrder::STATUS_OPEN;
        }
        foreach (config('inventory.order_statuses', []) as $status => $words) {
            if (in_array($v, array_map([SpreadsheetReader::class, 'normalize'], $words), true)) {
                return $status;
            }
        }

        return SalesOrder::STATUS_UNKNOWN;
    }

    /** Red za ručni unos, istog oblika kao normalizeRow. */
    public function blankRow(array $values): array
    {
        return $values + $this->normalizeRow([], []);
    }

    /** Spoljna šifra u izvoru; nova čeka potvrdu, tačno poklapanje SKU/EAN je samo prijedlog. */
    public function resolveAlias(Organization $organization, string $source, array $r): ItemAlias
    {
        $alias = ItemAlias::where('organization_id', $organization->id)->where('source', $source)->where('external_code', $r['sku'])->first();
        if ($alias) {
            return $alias;
        }
        $suggested = Item::where('organization_id', $organization->id)->where(fn ($q) => $q->where('sku', $r['sku'])->when($r['ean'] !== '', fn ($q) => $q->orWhere('ean', $r['ean'])))->first();
        $raw = array_intersect_key($r, array_flip(['sku', 'ean', 'name', 'brand', 'variant', 'color', 'size', 'collection', 'season', 'category']));

        return ItemAlias::create([
            'organization_id' => $organization->id, 'source' => $source, 'external_code' => $r['sku'], 'external_name' => Str::limit($r['name'], 250) ?: null, 'raw' => $raw,
            'suggested_item_id' => $suggested?->id, 'status' => $suggested ? ItemAlias::STATUS_SUGGESTED : ItemAlias::STATUS_PENDING,
        ]);
    }

    private function location(Organization $organization, string $name): StockLocation
    {
        $code = Str::of($name)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '-')->trim('-')->limit(40, '')->toString() ?: 'glavni';

        return StockLocation::firstOrCreate(['organization_id' => $organization->id, 'code' => $code], ['name' => $name, 'kind' => str_contains($code, 'tranzit') ? 'transit' : (str_contains($code, 'poslovnica') || str_contains($code, 'shop') || str_contains($code, 'radnja') ? 'shop' : 'warehouse')]);
    }

    /** @return list<array<string, mixed>> */
    private function movementRows(array $r, StockLocation $location, Organization $organization): array
    {
        $kind = $this->kind($r['kind']);
        $qty = $r['quantity'];
        $base = ['moved_on' => $r['date'] ?? now()->toDateString(), 'reference' => $r['reference'] ?: null, 'channel' => $r['channel'] ?: null, 'unit_cost' => $r['unit_cost'], 'currency' => $r['currency'] ?: ($r['unit_cost'] !== null ? 'BAM' : null)];
        if ($kind === 'transfer') {
            $to = $this->location($organization, $r['to_location'] ?: 'tranzit');

            return [
                ['kind' => 'transfer_out', 'location_id' => $location->id, 'quantity' => Money::neg(Money::abs($qty))] + $base,
                ['kind' => 'transfer_in', 'location_id' => $to->id, 'quantity' => Money::abs($qty)] + $base,
            ];
        }
        $signed = match ($kind) {
            'sale' => Money::neg(Money::abs($qty)),
            'receipt', 'return', 'opening' => Money::abs($qty),
            default => $qty, // usklađenje: predznak iz fajla
        };

        return [['kind' => $kind, 'location_id' => $location->id, 'quantity' => $signed] + $base];
    }

    /** Stanje na dan: razlika prema izračunatom stanju artikla na lokaciji ulazi kao usklađenje (procjena); nemapiran artikal: početno stanje. */
    private function snapshotRows(Organization $organization, ItemAlias $alias, StockLocation $location, array $r): array
    {
        $date = $r['date'] ?? now()->toDateString();
        $current = '0';
        if ($alias->item_id) {
            $current = (string) StockMovement::where('item_id', $alias->item_id)->where('location_id', $location->id)->whereDate('moved_on', '<=', $date)->sum('quantity');
        } else {
            $current = (string) StockMovement::where('item_alias_id', $alias->id)->where('location_id', $location->id)->whereDate('moved_on', '<=', $date)->sum('quantity');
        }
        $diff = Money::sub($r['quantity'], bcadd($current, '0', 3));
        if (Money::isZero($diff)) {
            return [];
        }
        $kind = Money::isZero($current) && Money::cmp($diff, '0') > 0 ? 'opening' : 'adjustment';

        return [['kind' => $kind, 'location_id' => $location->id, 'quantity' => bcadd($diff, '0', 3), 'moved_on' => $date, 'reference' => $r['reference'] ?: 'stanje '.$date, 'channel' => null, 'unit_cost' => $r['unit_cost'], 'currency' => $r['currency'] ?: ($r['unit_cost'] !== null ? 'BAM' : null)]];
    }

    private function kind(string $value): string
    {
        $v = SpreadsheetReader::normalize($value);
        if ($v === '') {
            return 'receipt';
        }
        foreach (config('inventory.kinds', []) as $kind => $words) {
            foreach ($words as $w) {
                if ($v === SpreadsheetReader::normalize($w) || str_starts_with($v, SpreadsheetReader::normalize($w))) {
                    return $kind;
                }
            }
        }

        return 'adjustment';
    }

    /** @return array<string, string> ključ aplikacije → zaglavlje u fajlu */
    public function columnMap(array $headers): array
    {
        $map = [];
        foreach (config('inventory.columns', []) as $key => $synonyms) {
            foreach ($synonyms as $s) {
                $n = SpreadsheetReader::normalize($s);
                if (in_array($n, $headers, true) && ! in_array($n, $map, true)) {
                    $map[$key] = $n;
                    break;
                }
            }
        }

        return $map;
    }

    public function normalizeRow(array $row, array $map): array
    {
        $get = fn ($k) => isset($map[$k]) ? trim((string) ($row[$map[$k]] ?? '')) : '';
        $qty = $get('quantity');
        $cost = $get('unit_cost');
        $date = $get('date');
        $price = $get('unit_price');
        $shipped = $get('shipped');

        return [
            'sku' => $get('sku'), 'ean' => $get('ean'), 'name' => $get('name'), 'brand' => $get('brand'), 'variant' => $get('variant'), 'color' => $get('color'), 'size' => $get('size'),
            'collection' => $get('collection'), 'season' => $get('season'), 'category' => $get('category'), 'location' => $get('location'), 'to_location' => $get('to_location'),
            'quantity' => $qty === '' ? null : Money::parse($qty), 'unit_cost' => $cost === '' ? null : Money::parse($cost), 'currency' => strtoupper($get('currency')),
            'date' => $date === '' ? null : $this->date($date), 'kind' => $get('kind'), 'reference' => $get('reference'), 'channel' => $get('channel'),
            'status' => $get('status'), 'shipped' => $shipped === '' ? null : Money::parse($shipped), 'unit_price' => $price === '' ? null : Money::parse($price),
        ];
    }

    private function date(string $text): ?string
    {
        foreach (['Y-m-d', 'd.m.Y', 'd.m.Y.', 'd/m/Y', 'Y-m-d H:i:s', 'd.m.Y H:i', 'd.m.y'] as $f) {
            try {
                $d = Carbon::createFromFormat($f, $text);
                if ($d !== false && $d->format($f) === $text) {
                    return $d->toDateString();
                }
            } catch (\Throwable) {
                continue;
            }
        }
        try {
            return Carbon::parse($text)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function rowRef(StoredFile $file, int $i, int $k, array $r): string
    {
        return substr($file->sha256, 0, 12).':'.hash('sha256', json_encode([$r['sku'], $r['location'], $r['date'], $r['kind'], $r['quantity'], $r['reference'], $k]));
    }

    private function store(string $path, Organization $organization, ?User $user, string $sha, ?string $originalName): StoredFile
    {
        $ext = strtolower(pathinfo($originalName ?? $path, PATHINFO_EXTENSION)) ?: 'bin';
        $key = 'inventory/'.date('Y/m').'/'.Str::random(40).'.'.$ext;
        Storage::disk(config('documents.disk', 'private_documents'))->put($key, file_get_contents($path));
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        return StoredFile::create([
            'organization_id' => $organization->id, 'storage_key' => $key, 'original_name' => $originalName ?? basename($path),
            'mime' => $finfo->file($path) ?: 'application/octet-stream', 'detected_mime' => $finfo->file($path) ?: null, 'size' => filesize($path), 'sha256' => $sha,
            'source' => 'inventory', 'quarantine_status' => 'clean', 'uploaded_by' => $user?->id,
        ]);
    }
}
