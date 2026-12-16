<?php

namespace App\Domain\Purchasing;

use App\Domain\Audit\Audit;
use App\Domain\Inventory\InventoryImport;
use App\Domain\Inventory\SpreadsheetReader;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\OrderLinking;
use App\Domain\Money\Money;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Stavke narudžbe dobavljaču: ručni unos ili fajl. Šifra dobavljača ide kroz isto mapiranje uz potvrdu kao i zalihe. */
class OrderLines
{
    public function __construct(private readonly InventoryImport $inventory, private readonly SpreadsheetReader $reader, private readonly OrderLinking $linking, private readonly Audit $audit) {}

    public function add(PurchaseOrder $order, ?Item $item, string $code, string $name, string $quantity, ?string $unitPrice, User $by): PurchaseOrderLine
    {
        return DB::transaction(function () use ($order, $item, $code, $name, $quantity, $unitPrice, $by) {
            $this->assertAcceptsLines($order);
            $line = $this->create($order, $item, $this->inventory->blankRow(['sku' => trim($code), 'name' => trim($name)]), $quantity, $unitPrice, $by);
            $this->linking->refreshOrderStatus($order);
            $this->audit->record('purchase.order_line.created', $line, null, $line->only(['purchase_order_id', 'code', 'item_id', 'quantity', 'unit_price']), null, $by->id);

            return $line;
        });
    }

    /**
     * Stavke iz CSV/XLSX. Šifra koja je već na narudžbi se preskače, pa ponovljeni fajl ne duplira robu u dolasku.
     *
     * @return array{imported: int, skipped: int}
     */
    public function import(PurchaseOrder $order, string $path, User $by): array
    {
        $data = $this->reader->read($path);
        $map = $this->inventory->columnMap($data['headers']);
        if (! isset($map['sku'], $map['quantity'])) {
            throw new InvoiceRuleViolation('Fajl mora imati kolonu šifre i količine.');
        }

        return DB::transaction(function () use ($order, $data, $map, $by) {
            $this->assertAcceptsLines($order);
            $existing = [];
            foreach ($order->lines()->pluck('code') as $code) {
                $existing[mb_strtolower((string) $code)] = true;
            }
            $stats = ['imported' => 0, 'skipped' => 0];
            foreach ($data['rows'] as $row) {
                $r = $this->inventory->normalizeRow($row, $map);
                $key = mb_strtolower($r['sku']);
                if ($r['sku'] === '' || $r['quantity'] === null || Money::cmp($r['quantity'], '0') <= 0 || isset($existing[$key])) {
                    $stats['skipped']++;

                    continue;
                }
                $existing[$key] = true;
                $this->create($order, null, $r, $r['quantity'], $r['unit_price'] ?? $r['unit_cost'], $by);
                $stats['imported']++;
            }
            $this->linking->refreshOrderStatus($order);
            $this->audit->record('purchase.order_lines.imported', $order, null, $stats, null, $by->id);

            return $stats;
        });
    }

    /** Ispravka naručene količine uz razlog (ostatak otkazan = količina jednaka primljenoj). Stara vrijednost ostaje u auditu. */
    public function changeQuantity(PurchaseOrderLine $line, string $quantity, string $reason, User $by): void
    {
        DB::transaction(function () use ($line, $quantity, $reason, $by) {
            $line->load('receiptLines');
            if (bccomp($quantity, $line->receivedQuantity(), 3) < 0) {
                throw new InvoiceRuleViolation('Količina ne može biti manja od već primljene.');
            }
            $before = $line->only(['quantity']);
            $line->update(['quantity' => $quantity]);
            $this->linking->refreshOrderStatus($line->order);
            $this->audit->record('purchase.order_line.quantity', $line, $before, $line->only(['quantity']), $reason, $by->id);
        });
    }

    private function create(PurchaseOrder $order, ?Item $item, array $r, string $quantity, ?string $price, User $by): PurchaseOrderLine
    {
        if ($item === null && $r['sku'] === '') {
            throw new InvoiceRuleViolation('Izaberi artikal ili upiši šifru dobavljača.');
        }
        $alias = $item === null ? $this->inventory->resolveAlias($order->organization, 'supplier:'.$order->partner_id, $r) : null;

        return PurchaseOrderLine::create([
            'purchase_order_id' => $order->id, 'line_no' => ((int) PurchaseOrderLine::where('purchase_order_id', $order->id)->max('line_no')) + 1,
            'item_id' => $item?->id, 'item_alias_id' => $alias?->id, 'code' => $item?->sku ?? $r['sku'], 'name' => $item?->name ?? ($r['name'] ?: $r['sku']),
            'quantity' => bcadd($quantity, '0', 3), 'unit_price' => $price, 'created_by' => $by->id,
        ]);
    }

    private function assertAcceptsLines(PurchaseOrder $order): void
    {
        if (in_array($order->status, [PurchaseOrder::STATUS_RECEIVED, PurchaseOrder::STATUS_CANCELLED], true)) {
            throw new InvoiceRuleViolation('Narudžba je zatvorena; stavke se ne dodaju.');
        }
        if ($order->receipts()->whereDoesntHave('lines')->exists()) {
            throw new InvoiceRuleViolation('Narudžba već ima prijem bez stavki, pa se ne zna šta je od robe stiglo.');
        }
    }
}
