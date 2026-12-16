<?php

namespace App\Domain\Invoices;

use App\Domain\Money\Money;
use App\Models\GoodsReceipt;
use App\Models\Invoice;
use App\Models\InvoiceOrderLink;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use Illuminate\Support\Collection;

/**
 * Plaćena roba koja nije stigla (codex 4.1): avansi i plaćene fakture vezane za narudžbe bez prijema ili s djelimičnim prijemom.
 */
final class PaidNotReceived
{
    /**
     * @return Collection<int, array{invoice: Invoice, purchase_order: PurchaseOrder, paid: string, received: string, outstanding: string, currency: string}>
     */
    public static function list(Organization $organization): Collection
    {
        $rows = collect();
        $orders = PurchaseOrder::query()->where('organization_id', $organization->id)
            ->whereIn('status', [PurchaseOrder::STATUS_OPEN, PurchaseOrder::STATUS_PARTIALLY_RECEIVED])->get();

        foreach ($orders as $order) {
            $received = GoodsReceipt::query()->where('purchase_order_id', $order->id)->get()
                ->reduce(fn ($c, GoodsReceipt $r) => Money::add($c, $r->total_amount), '0');
            $links = InvoiceOrderLink::query()->where('purchase_order_id', $order->id)->with('invoice')->get();
            foreach ($links as $link) {
                $invoice = $link->invoice;
                if ($invoice === null || in_array($invoice->status, InvoiceStatus::CLOSED, true)) {
                    continue;
                }
                $paid = OpenAmount::paid($invoice);
                if (Money::cmp($paid, '0') <= 0) {
                    continue;
                }
                $outstanding = Money::max('0', Money::sub($paid, $received));
                if (Money::cmp($outstanding, '0') <= 0) {
                    continue;
                }
                $rows->push([
                    'invoice' => $invoice, 'purchase_order' => $order, 'paid' => $paid, 'received' => $received,
                    'outstanding' => $outstanding, 'currency' => $invoice->currency,
                ]);
            }
        }

        return $rows;
    }
}
