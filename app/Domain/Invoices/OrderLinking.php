<?php

namespace App\Domain\Invoices;

use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Money\Money;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\Invoice;
use App\Models\InvoiceOrderLink;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Uparivanje narudžba ↔ prijem ↔ faktura: djelimične isporuke, više faktura po narudžbi, jedna faktura za više brendova (brand na stavci).
 */
class OrderLinking
{
    public function linkInvoiceToOrder(Invoice $invoice, PurchaseOrder $order, ?string $amount = null, ?GoodsReceipt $receipt = null): InvoiceOrderLink
    {
        if ($invoice->partner_id !== $order->partner_id) {
            throw new InvoiceRuleViolation('Faktura i narudžba nisu od istog partnera.');
        }
        if ($receipt && $receipt->purchase_order_id !== null && $receipt->purchase_order_id !== $order->id) {
            throw new InvoiceRuleViolation('Prijem pripada drugoj narudžbi.');
        }

        return InvoiceOrderLink::create([
            'invoice_id' => $invoice->id, 'purchase_order_id' => $order->id, 'goods_receipt_id' => $receipt?->id,
            'amount' => $amount !== null ? Money::parse($amount) : $invoice->gross_amount,
        ]);
    }

    public function recordReceipt(PurchaseOrder $order, array $data): GoodsReceipt
    {
        $receipt = GoodsReceipt::create(array_merge([
            'organization_id' => $order->organization_id, 'purchase_order_id' => $order->id, 'partner_id' => $order->partner_id,
            'currency' => $order->currency, 'received_on' => now()->toDateString(),
        ], $data));
        $this->refreshOrderStatus($order);

        return $receipt;
    }

    /**
     * Prijem po stavkama: umanjuje robu u dolasku. Iznos prijema je zbir po cijenama stavki, osim kad je upisan iznos iz dokumenta.
     *
     * @param  array<int, string>  $quantities  ID stavke narudžbe → primljena količina
     */
    public function recordLineReceipt(PurchaseOrder $order, array $data, array $quantities): GoodsReceipt
    {
        $quantities = array_filter($quantities, fn ($q) => bccomp($q, '0', 3) > 0);
        if ($quantities === []) {
            throw new InvoiceRuleViolation('Upiši primljenu količinu bar za jednu stavku.');
        }

        return DB::transaction(function () use ($order, $data, $quantities) {
            $lines = PurchaseOrderLine::where('purchase_order_id', $order->id)->whereIn('id', array_keys($quantities))->get();
            if ($lines->count() !== count($quantities)) {
                throw new InvoiceRuleViolation('Stavka ne pripada ovoj narudžbi.');
            }
            if (($data['total_amount'] ?? null) === null) {
                if ($lines->contains(fn ($l) => $l->unit_price === null)) {
                    throw new InvoiceRuleViolation('Neka stavka nema cijenu: upiši iznos prijema iz dokumenta.');
                }
                $data['total_amount'] = $lines->reduce(fn ($c, $l) => Money::add($c, Money::mul($quantities[$l->id], (string) $l->unit_price)), '0');
            }
            $receipt = GoodsReceipt::create(array_merge([
                'organization_id' => $order->organization_id, 'purchase_order_id' => $order->id, 'partner_id' => $order->partner_id,
                'currency' => $order->currency, 'received_on' => now()->toDateString(),
            ], $data));
            foreach ($quantities as $lineId => $quantity) {
                GoodsReceiptLine::create(['goods_receipt_id' => $receipt->id, 'purchase_order_line_id' => $lineId, 'quantity' => $quantity]);
            }
            $this->refreshOrderStatus($order);

            return $receipt;
        });
    }

    public function refreshOrderStatus(PurchaseOrder $order): PurchaseOrder
    {
        $lines = PurchaseOrderLine::with('receiptLines')->where('purchase_order_id', $order->id)->get();
        if ($lines->isNotEmpty()) {
            return $this->refreshStatusByLines($order, $lines);
        }
        $received = GoodsReceipt::query()->where('purchase_order_id', $order->id)->get()
            ->reduce(fn ($c, GoodsReceipt $r) => Money::add($c, $r->total_amount), '0');
        $status = match (true) {
            Money::cmp($received, '0') <= 0 => PurchaseOrder::STATUS_OPEN,
            $order->total_amount !== null && Money::cmp($received, $order->total_amount) >= 0 => PurchaseOrder::STATUS_RECEIVED,
            default => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
        };
        if ($order->status !== PurchaseOrder::STATUS_CANCELLED && $order->status !== $status) {
            $order->status = $status;
            $order->save();
        }

        return $order;
    }

    /** Narudžba sa stavkama: status prate količine, ne iznos (cijena na fakturi može odstupati). */
    private function refreshStatusByLines(PurchaseOrder $order, Collection $lines): PurchaseOrder
    {
        $anyReceived = $lines->contains(fn ($l) => bccomp($l->receivedQuantity(), '0', 3) > 0);
        $anyOpen = $lines->contains(fn ($l) => bccomp($l->outstandingQuantity(), '0', 3) > 0);
        $status = match (true) {
            ! $anyOpen => $anyReceived ? PurchaseOrder::STATUS_RECEIVED : PurchaseOrder::STATUS_CANCELLED, // sve količine svedene na nulu
            $anyReceived => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
            default => PurchaseOrder::STATUS_OPEN,
        };
        if ($order->status !== PurchaseOrder::STATUS_CANCELLED && $order->status !== $status) {
            $order->update(['status' => $status]);
        }

        return $order;
    }

    /** Iznos faktura vezanih za narudžbu, po brendu (brand sa stavke, ili sa fakture kad stavke nemaju brend). */
    public static function invoicedByBrand(PurchaseOrder $order): array
    {
        $byBrand = [];
        foreach (InvoiceOrderLink::query()->where('purchase_order_id', $order->id)->with('invoice.lines')->get() as $link) {
            $invoice = $link->invoice;
            if ($invoice === null || in_array($invoice->status, InvoiceStatus::CLOSED, true)) {
                continue;
            }
            $lines = $invoice->lines;
            if ($lines->isEmpty()) {
                $brand = $invoice->brand ?? 'nepoznato';
                $byBrand[$brand] = Money::add($byBrand[$brand] ?? '0', $link->amount ?? $invoice->gross_amount);
                continue;
            }
            foreach ($lines as $line) {
                $brand = $line->brand ?? $invoice->brand ?? 'nepoznato';
                $byBrand[$brand] = Money::add($byBrand[$brand] ?? '0', $line->amount);
            }
        }

        return $byBrand;
    }
}
