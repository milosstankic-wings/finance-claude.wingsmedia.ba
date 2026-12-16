<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Money\Money;
use App\Domain\Audit\Audit;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\OrderLinking;
use App\Domain\Purchasing\OrderPlanSync;
use App\Domain\Purchasing\ProformaInput;
use App\Domain\Purchasing\ProformaSimulator;
use App\Models\BankAccount;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\PurchaseOrder;
use App\Models\PurchaseSimulation;
use App\Models\Scenario;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Nabavka: simulator proforme, narudžbe, vezivanje faktura i prijema. Narudžba ulazi u plan dok nije fakturisana. */
class PurchasingController extends Controller
{
    public function index(Request $request, ProformaSimulator $simulator, OrderPlanSync $orderSync): View
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::PURCHASING_VIEW), 403);
        $org = $user->organization;
        $today = Carbon::today('Europe/Sarajevo');
        $scenario = Scenario::where('organization_id', $org->id)->orderByDesc('is_default')->first();

        $simulation = null;
        $input = null;
        if ($request->filled('quantity') && $request->filled('unit_price') && $scenario) {
            $input = ProformaInput::fromArray($request->query());
            $simulation = $simulator->simulate($org, $scenario, $input, $today);
        }

        $orders = PurchaseOrder::with(['partner', 'receipts', 'invoiceLinks.invoice'])->where('organization_id', $org->id)
            ->orderByRaw("case status when 'open' then 0 when 'partially_received' then 1 when 'received' then 2 else 3 end")->orderByDesc('expected_on')->get()
            ->each(fn ($o) => $o->uninvoiced = $orderSync->uninvoiced($o));

        return view('purchasing.index', [
            'today' => $today,
            'input' => $input,
            'simulation' => $simulation,
            'variants' => ProformaSimulator::VARIANTS,
            'orders' => $orders,
            'invoicedByBrand' => $orders->mapWithKeys(fn ($o) => [$o->id => OrderLinking::invoicedByBrand($o)]),
            'partners' => Partner::where('organization_id', $org->id)->where('is_supplier', true)->orderBy('name')->get(['id', 'name', 'default_currency']),
            'accounts' => BankAccount::where('organization_id', $org->id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'currency']),
            'saved' => PurchaseSimulation::with(['partner', 'order'])->where('organization_id', $org->id)->orderByDesc('id')->limit(20)->get(),
            'openInvoices' => Invoice::where('organization_id', $org->id)->where('direction', 'payable')->whereNotIn('status', InvoiceStatus::CLOSED)->orderByDesc('issue_date')->get(['id', 'number', 'partner_id', 'gross_amount', 'currency']),
            'canEdit' => $user->can(Permissions::PURCHASING_EDIT) || $user->can(Permissions::INVOICES_APPROVE),
            'scenario' => $scenario,
        ]);
    }

    /** Sačuvaj simulaciju (ulazi i rezultati) i po želji napravi narudžbu iz izabrane varijante. */
    public function save(Request $request, ProformaSimulator $simulator, OrderPlanSync $orderSync, Audit $audit): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::PURCHASING_EDIT) || $user->can(Permissions::INVOICES_APPROVE), 403);
        $data = $request->validate(['name' => 'required|string|max:120', 'partner_id' => 'nullable|integer', 'variant' => 'nullable|in:regular,reduced,deferred', 'order_number' => 'nullable|string|max:80', 'brand' => 'nullable|string|max:80', 'inputs' => 'required|array']);
        $org = $user->organization;
        $scenario = Scenario::where('organization_id', $org->id)->orderByDesc('is_default')->first();
        abort_if($scenario === null, 404, 'Nema scenarija.');
        $partner = isset($data['partner_id']) ? Partner::where('organization_id', $org->id)->find($data['partner_id']) : null;
        $input = ProformaInput::fromArray($data['inputs']);
        $result = $simulator->simulate($org, $scenario, $input, Carbon::today('Europe/Sarajevo'));

        $simulation = PurchaseSimulation::create(['organization_id' => $org->id, 'partner_id' => $partner?->id, 'name' => $data['name'], 'inputs' => $input->toArray(), 'results' => $result, 'created_by' => $user->id]);
        $audit->record('purchase.simulation.saved', $simulation, null, ['name' => $data['name'], 'variant' => $data['variant'] ?? null], null, $user->id);

        if (! empty($data['variant'])) {
            if ($partner === null) {
                return back()->with('error', 'Za narudžbu izaberi dobavljača.');
            }
            $v = $result['variants'][$data['variant']];
            if ($v['quantity'] <= 0) {
                return back()->with('error', 'Varijanta nema količinu.');
            }
            $order = PurchaseOrder::create([
                'organization_id' => $org->id, 'partner_id' => $partner->id, 'number' => $data['order_number'] ?: 'PO-'.now()->format('Y').'-'.str_pad((string) (PurchaseOrder::where('organization_id', $org->id)->count() + 1), 3, '0', STR_PAD_LEFT),
                'ordered_on' => $v['order_date'], 'expected_on' => $v['receipt_date'], 'currency' => $input->currency, 'total_amount' => $v['goods'],
                'cash_schedule' => array_values(array_filter($v['schedule'], fn ($s) => $s['currency'] === $input->currency && Money::cmp((string) $s['amount'], '0') < 0)),
                'status' => PurchaseOrder::STATUS_OPEN, 'brand' => $data['brand'] ?? null, 'note' => 'Iz simulacije „'.$data['name'].'“, varijanta: '.ProformaSimulator::VARIANTS[$data['variant']], 'created_by' => $user->id,
            ]);
            $simulation->update(['purchase_order_id' => $order->id]);
            $orderSync->sync($org, Carbon::today('Europe/Sarajevo'));
            $audit->record('purchase.order.created', $order, null, $order->only(['number', 'partner_id', 'total_amount', 'currency', 'expected_on']), 'simulacija #'.$simulation->id, $user->id);

            return redirect()->route('purchasing.index')->with('status', 'Narudžba '.$order->number.' napravljena i ušla u plan kao vjerovatan odliv.');
        }

        return redirect()->route('purchasing.index')->with('status', 'Simulacija sačuvana.');
    }

    public function link(Request $request, PurchaseOrder $order, OrderLinking $linking, OrderPlanSync $orderSync): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        $data = $request->validate(['invoice_id' => 'required|integer', 'amount' => 'nullable|regex:/^\d{1,13}([.,]\d{1,2})?$/']);
        $invoice = Invoice::where('organization_id', $order->organization_id)->findOrFail($data['invoice_id']);
        try {
            $linking->linkInvoiceToOrder($invoice, $order, isset($data['amount']) && $data['amount'] !== '' ? str_replace(',', '.', $data['amount']) : null);
        } catch (InvoiceRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }
        $orderSync->sync($request->user()->organization, Carbon::today('Europe/Sarajevo'));

        return back()->with('status', 'Faktura '.$invoice->number.' vezana za narudžbu '.$order->number.'; plan umanjen za fakturisani dio.');
    }

    public function receipt(Request $request, PurchaseOrder $order, OrderLinking $linking, OrderPlanSync $orderSync): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        $data = $request->validate(['number' => 'required|string|max:80', 'received_on' => 'required|date', 'total_amount' => 'required|regex:/^\d{1,13}([.,]\d{1,2})?$/']);
        $linking->recordReceipt($order, ['number' => $data['number'], 'received_on' => $data['received_on'], 'total_amount' => str_replace(',', '.', $data['total_amount'])]);
        $orderSync->sync($request->user()->organization, Carbon::today('Europe/Sarajevo'));

        return back()->with('status', 'Prijem evidentiran; status narudžbe osvježen.');
    }

    private function authorizeOrder(Request $request, PurchaseOrder $order): void
    {
        abort_unless($request->user()->can(Permissions::PURCHASING_EDIT) || $request->user()->can(Permissions::INVOICES_APPROVE), 403);
        abort_unless($order->organization_id === $request->user()->organization_id, 404);
    }
}
