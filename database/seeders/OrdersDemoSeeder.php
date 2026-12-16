<?php

namespace Database\Seeders;

use App\Domain\Inventory\InventoryImport;
use App\Domain\Invoices\AllocationService;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\InvoiceType;
use App\Domain\Invoices\OrderLinking;
use App\Domain\Purchasing\OrderLines;
use App\Domain\Purchasing\OrderPlanSync;
use App\Models\BankAccount;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\PurchaseOrder;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Demo rezervacija, robe u dolasku i avansa (sintetički podaci). Može se pokrenuti sam na postojećem demou; drugi put ne mijenja ništa. */
class OrdersDemoSeeder extends Seeder
{
    public function run(): void
    {
        $org = Organization::query()->where('is_default', true)->first() ?? Organization::query()->first();
        $milos = User::where('email', 'milos@demo.local')->first();
        $ena = User::where('email', 'ena@demo.local')->first();
        $vesna = Partner::where('name', 'like', 'Vesna%')->first();
        $item = Item::where('sku', 'VES-77')->first();
        if (! $org || ! $milos || ! $ena || ! $vesna || ! $item) {
            return;
        }
        $inventory = app(InventoryImport::class);
        if (! PurchaseOrder::where('organization_id', $org->id)->where('number', 'PO-2026-014')->exists()) {
            DB::transaction(fn () => $this->order($org, $milos, $ena, $vesna, $item));
            $inventory->import(database_path('seeders/data/narudzbe_kupaca_demo.csv'), $org, 'webshop:bts', 'orders', $milos, 'narudzbe_kupaca_demo.csv');
            foreach (ItemAlias::where('organization_id', $org->id)->where('source', 'webshop:bts')->whereNull('item_id')->get() as $alias) {
                if ($match = Item::where('organization_id', $org->id)->where('sku', $alias->external_code)->first()) {
                    $inventory->confirmAlias($alias, $match, $milos);
                }
            }
        }
        app(OrderPlanSync::class)->sync($org, Carbon::today('Europe/Sarajevo'));
    }

    /** Narudžba s dvije stavke (jedna čeka mapiranje), plaćen avans 30 % i djelimičan prijem. */
    private function order(Organization $org, User $milos, User $ena, Partner $vesna, Item $item): void
    {
        $order = PurchaseOrder::create(['organization_id' => $org->id, 'partner_id' => $vesna->id, 'number' => 'PO-2026-014', 'ordered_on' => now()->subDays(20)->toDateString(), 'expected_on' => now()->addDays(25)->toDateString(),
            'currency' => 'EUR', 'total_amount' => '1600.00', 'brand' => 'Vesna', 'status' => PurchaseOrder::STATUS_OPEN, 'created_by' => $milos->id]);
        $lines = app(OrderLines::class);
        $first = $lines->add($order, $item, '', '', '500', '2.00', $milos);
        $lines->add($order, null, 'VSN-PROL-27', 'Čarape Vesna proljeće 2027', '200', '3.00', $milos);

        $invoices = app(InvoiceService::class);
        $proforma = $invoices->create(['organization_id' => $org->id, 'partner_id' => $vesna->id, 'direction' => InvoiceType::DIRECTION_PAYABLE, 'type' => InvoiceType::PROFORMA, 'number' => 'PRO-2026-131', 'currency' => 'EUR', 'gross_amount' => '1600.00',
            'issue_date' => now()->subDays(19)->toDateString(), 'due_date' => now()->addDays(25)->toDateString(), 'order_reference' => 'PO-2026-014', 'brand' => 'Vesna', 'fx_rate' => '1.95583'], $ena);
        $proforma = $invoices->approve($invoices->submitForApproval($invoices->verify($proforma, $ena), $ena), $milos, 'Odobren avans 30 %');
        app(OrderLinking::class)->linkInvoiceToOrder($proforma, $order);
        if ($account = BankAccount::where('organization_id', $org->id)->where('currency', 'EUR')->orderBy('id')->first()) {
            $advance = Transaction::create(['organization_id' => $org->id, 'bank_account_id' => $account->id, 'booked_on' => now()->subDays(18)->toDateString(), 'value_date' => now()->subDays(18)->toDateString(), 'amount' => '-480.00', 'currency' => 'EUR',
                'fx_rate' => '1.95583', 'amount_bam' => '-938.80', 'counterparty_name' => $vesna->name, 'reference' => 'PRO-2026-131', 'description' => 'Avans 30 % po predračunu PRO-2026-131 (demo)', 'kind' => 'external', 'flow_class' => 'operating', 'match_status' => 'matched', 'classified_by' => 'rule']);
            app(AllocationService::class)->allocatePayment($proforma, $advance, '480.00', $milos);
        }
        app(OrderLinking::class)->recordLineReceipt($order, ['number' => 'PR-2026-044', 'received_on' => now()->subDays(2)->toDateString()], [$first->id => '100']);
    }
}
