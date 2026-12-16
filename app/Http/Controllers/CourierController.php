<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Courier\CourierPlanSync;
use App\Domain\Courier\CourierService;
use App\Domain\Export\Exporter;
use App\Domain\Money\Money;
use App\Models\CourierImport;
use App\Models\CourierSettlement;
use App\Models\CourierShipment;
use App\Models\Invoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Kuriri: pošiljke, otkupi, obračuni i uplate X Expressa u jednom lancu; isporučeno a nedoznačeno; neslaganja. */
class CourierController extends Controller
{
    public function index(Request $request, CourierService $courier, CourierPlanSync $plan, Exporter $exporter): View|StreamedResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::COURIER_VIEW), 403);
        $org = $user->organization;
        $today = Carbon::today('Europe/Sarajevo');
        $filters = ['status' => $request->query('status'), 'q' => $request->query('q')];

        $shipments = CourierShipment::with(['invoice', 'partner', 'settlement'])->where('organization_id', $org->id)
            ->when($filters['status'] === 'unremitted', fn ($q) => $q->where('status', 'delivered')->whereNull('settlement_id'))
            ->when($filters['status'] === 'unmatched', fn ($q) => $q->whereNull('invoice_id')->where('match_status', '!=', 'ignored'))
            ->when($filters['status'] === 'discrepancy', fn ($q) => $q->whereNotNull('discrepancy'))
            ->when($filters['status'] === 'returned', fn ($q) => $q->where('status', 'returned'))
            ->when(! empty($filters['q']), fn ($q) => $q->where(fn ($w) => $w->where('shipment_number', 'like', '%'.$filters['q'].'%')->orWhere('reference', 'like', '%'.$filters['q'].'%')->orWhere('recipient_name', 'like', '%'.$filters['q'].'%')))
            ->orderByDesc('id')->limit(300)->get();

        if ($request->filled('export')) {
            $rows = $shipments->map(fn ($s) => ['shipment_number' => $s->shipment_number, 'reference' => $s->reference, 'recipient' => $s->recipient_name, 'invoice' => $s->invoice?->number, 'cod_amount' => $s->cod_amount, 'status' => CourierShipment::STATUSES[$s->status] ?? $s->status, 'delivered_on' => $s->delivered_on, 'settlement' => $s->settlement?->number, 'settled_amount' => $s->settled_amount, 'commission' => $s->commission_amount, 'discrepancy' => $s->discrepancy])->all();
            $columns = [['key' => 'shipment_number', 'label' => 'Pošiljka'], ['key' => 'reference', 'label' => 'Referenca'], ['key' => 'recipient', 'label' => 'Primalac'], ['key' => 'invoice', 'label' => 'Faktura'], ['key' => 'cod_amount', 'label' => 'Otkup', 'type' => 'money'], ['key' => 'status', 'label' => 'Status'], ['key' => 'delivered_on', 'label' => 'Isporučeno', 'type' => 'date'], ['key' => 'settlement', 'label' => 'Obračun'], ['key' => 'settled_amount', 'label' => 'Naplaćeno', 'type' => 'money'], ['key' => 'commission', 'label' => 'Provizija', 'type' => 'money'], ['key' => 'discrepancy', 'label' => 'Neslaganje']];

            return $exporter->stream('kuriri', $columns, $rows, (string) $request->query('export'), $user, array_filter($filters));
        }

        $all = CourierShipment::where('organization_id', $org->id);
        $unremitted = (clone $all)->where('status', 'delivered')->whereNull('settlement_id')->get();
        $alertDays = (int) config('courier.unremitted_alert_days', 14);
        $settlements = CourierSettlement::with(['invoice', 'transaction'])->where('organization_id', $org->id)->orderByDesc('settled_on')->orderByDesc('id')->limit(50)->get();
        $rate = $plan->averageCommissionRate($org);

        return view('courier.index', [
            'today' => $today, 'filters' => $filters, 'shipments' => $shipments, 'settlements' => $settlements,
            'unremittedCount' => $unremitted->count(), 'unremittedAmount' => $unremitted->sum(fn ($s) => (string) ($s->cod_amount ?? '0')) === 0 ? '0' : $unremitted->reduce(fn ($c, $s) => Money::add($c, (string) ($s->cod_amount ?? '0')), '0'),
            'unremittedLate' => $unremitted->filter(fn ($s) => $s->delivered_on && (int) $s->delivered_on->diffInDays($today) > $alertDays)->count(),
            'unremittedUnknown' => $unremitted->whereNull('cod_amount')->count(),
            'openSettlements' => $settlements->where('status', '!=', 'paid'),
            'openNet' => $settlements->where('status', '!=', 'paid')->reduce(fn ($c, $s) => Money::add($c, (string) $s->net_amount), '0'),
            'unmatched' => (clone $all)->whereNull('invoice_id')->where('match_status', '!=', 'ignored')->where('status', '!=', 'returned')->count(),
            'discrepancies' => (clone $all)->whereNotNull('discrepancy')->count(),
            'rate' => $rate, 'alertDays' => $alertDays,
            'imports' => CourierImport::with(['file', 'createdBy'])->where('organization_id', $org->id)->orderByDesc('id')->limit(8)->get(),
            'couriers' => config('courier.couriers'), 'canEdit' => $user->can(Permissions::COURIER_EDIT),
        ]);
    }

    public function import(Request $request, CourierService $courier): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::COURIER_EDIT), 403);
        $data = $request->validate([
            'file' => 'required|file|max:20480|mimes:csv,txt,xlsx', 'courier' => 'required|string|max:30', 'profile' => 'required|in:shipments,settlement',
            'settlement_number' => 'required_if:profile,settlement|nullable|string|max:80', 'settled_on' => 'required_if:profile,settlement|nullable|date', 'declared_net' => 'nullable|string|max:30',
        ]);
        abort_unless(array_key_exists($data['courier'], config('courier.couriers')), 422);
        try {
            if ($data['profile'] === 'settlement') {
                $declared = ! empty($data['declared_net']) ? Money::parse($data['declared_net']) : null;
                $result = $courier->importSettlement($data['file']->getRealPath(), $user->organization, $data['courier'], trim($data['settlement_number']), Carbon::parse($data['settled_on']), $declared, $user, $data['file']->getClientOriginalName());
                $courier->matchPayments($user->organization, $user);
            } else {
                $result = $courier->importShipments($data['file']->getRealPath(), $user->organization, $data['courier'], $user, $data['file']->getClientOriginalName());
            }
            app(\App\Domain\Treasury\PlanEventSync::class)->sync($user->organization, Carbon::today('Europe/Sarajevo'));
        } catch (\Throwable $e) {
            return back()->with('error', 'Uvoz nije uspio: '.$e->getMessage());
        }
        if ($result->status === 'duplicate') {
            return back()->with('error', 'Isti fajl je već uvezen; ništa nije promijenjeno.');
        }

        return back()->with('status', sprintf('Novih %d, ažuriranih %d, preskočenih %d, bez fakture %d.', $result->imported, $result->updated, $result->skipped, $result->unmatched));
    }

    public function link(Request $request, CourierShipment $shipment, CourierService $courier): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::COURIER_EDIT), 403);
        abort_unless($shipment->organization_id === $user->organization_id, 404);
        $data = $request->validate(['action' => 'required|in:link,ignore', 'invoice_number' => 'nullable|string|max:80', 'reason' => 'nullable|string|max:255']);
        if ($data['action'] === 'ignore') {
            $courier->ignoreShipment($shipment, $user, $data['reason'] ?: 'Bez fakture u aplikaciji');

            return back()->with('status', 'Pošiljka označena bez fakture.');
        }
        $invoice = Invoice::where('organization_id', $user->organization_id)->where('direction', 'receivable')->where('normalized_number', \App\Domain\Invoices\InvoiceNumber::normalize($data['invoice_number'] ?? ''))->first();
        if (! $invoice) {
            return back()->with('error', 'Nema izlazne fakture s tim brojem.');
        }
        try {
            $courier->linkManually($shipment, $invoice, $user);
            app(\App\Domain\Treasury\PlanEventSync::class)->sync($user->organization, Carbon::today('Europe/Sarajevo'));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Pošiljka vezana za fakturu '.$invoice->number.'.');
    }

    public function matchPayments(Request $request, CourierService $courier): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::COURIER_EDIT), 403);
        $n = $courier->matchPayments($user->organization, $user);
        app(\App\Domain\Treasury\PlanEventSync::class)->sync($user->organization, Carbon::today('Europe/Sarajevo'));

        return back()->with('status', $n ? "Upareno uplata: $n." : 'Nema nove uplate kurira koja odgovara otvorenom obračunu.');
    }
}
