<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Access\Scope;
use App\Domain\Erp\CancelledInErp;
use App\Domain\Invoices\Exceptions\ConcurrentModification;
use App\Domain\Invoices\Exceptions\FourEyesViolation;
use App\Domain\Invoices\Exceptions\InvalidTransition;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Invoices\PaidNotReceived;
use App\Domain\Invoices\TotalExposure;
use App\Models\Invoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Obaveze: lista, detalj i prelazi statusa. Pravila su u InvoiceService; ovdje samo prikaz i poruke.
 */
class InvoicesController extends Controller
{
    public function index(Request $request): View|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless($request->user()->can(Permissions::INVOICES_VIEW), 403);
        $user = $request->user();
        $scope = Scope::forUser($user);
        $status = $request->query('status');
        $direction = $request->query('direction', 'payable');
        $q = trim((string) $request->query('q'));

        $base = Invoice::query()->where('organization_id', $user->organization_id);
        $scope->applyToInvoices($base);
        $base->where('direction', $direction);

        $counts = (clone $base)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        $query = (clone $base)->with(['partner', 'document'])
            ->when($status === 'open', fn ($qq) => $qq->whereIn('status', InvoiceStatus::OPEN_FOR_PAYMENT))
            ->when($status && $status !== 'open', fn ($qq) => $qq->where('status', $status))
            ->when($q !== '', fn ($qq) => $qq->where(fn ($w) => $w->where('number', 'like', "%$q%")->orWhereHas('partner', fn ($p) => $p->where('name', 'like', "%$q%"))))
            ->orderByRaw("case when status in ('awaiting_approval') then 0 when status in ('verified') then 1 when status in ('approved','payment_planned','partially_paid') then 2 else 3 end")
            ->orderBy('due_date');

        if ($request->filled('export')) {
            return app(\App\Domain\Export\Exporter::class)->stream($direction === 'payable' ? 'obaveze' : 'potrazivanja', [
                ['key' => 'partner', 'label' => 'Partner'], ['key' => 'number', 'label' => 'Broj'], ['key' => 'type', 'label' => 'Tip'], ['key' => 'issue_date', 'label' => 'Datum', 'type' => 'date'], ['key' => 'due_date', 'label' => 'Dospijeće', 'type' => 'date'],
                ['key' => 'gross_amount', 'label' => 'Iznos', 'type' => 'money'], ['key' => 'open_amount', 'label' => 'Otvoreno', 'type' => 'money'], ['key' => 'currency', 'label' => 'Valuta'], ['key' => 'status', 'label' => 'Status'], ['key' => 'brand', 'label' => 'Brend'], ['key' => 'order_reference', 'label' => 'Narudžba'], ['key' => 'probable', 'label' => 'Vjerovatno'],
            ], (clone $query)->limit(5000)->get()->map(fn ($i) => [
                'partner' => $i->partner?->name, 'number' => $i->number, 'type' => $i->type, 'issue_date' => $i->issue_date, 'due_date' => $i->due_date, 'gross_amount' => $i->gross_amount,
                'open_amount' => in_array($i->status, InvoiceStatus::CLOSED, true) ? '0' : OpenAmount::of($i), 'currency' => $i->currency, 'status' => InvoiceStatus::LABELS[$i->status] ?? $i->status, 'brand' => $i->brand, 'order_reference' => $i->order_reference, 'probable' => $i->is_probable ? 'da' : '',
            ]), (string) $request->query('export'), $user, ['direction' => $direction, 'status' => $status, 'q' => $q]);
        }

        $invoices = $query->paginate(50)->withQueryString();
        $invoices->getCollection()->each(fn ($i) => $i->open_amount = in_array($i->status, InvoiceStatus::CLOSED, true) ? '0.0000' : OpenAmount::of($i));

        return view('invoices.index', [
            'invoices' => $invoices,
            'counts' => $counts,
            'status' => $status,
            'direction' => $direction,
            'q' => $q,
            'exposure' => $scope->allInvoices ? TotalExposure::payables($user->organization, $direction) : null,
            'paidNotReceived' => $scope->allInvoices && $direction === 'payable' ? PaidNotReceived::list($user->organization) : collect(),
            'scope' => $scope,
        ]);
    }

    public function show(Request $request, Invoice $invoice): View
    {
        $this->authorizeView($request, $invoice);
        $invoice->load(['partner', 'document', 'lines', 'statusHistory.user', 'allocations.transaction', 'allocations.counterInvoice', 'counterAllocations.invoice', 'relatedInvoice', 'partnerBankAccount', 'enteredBy', 'verifiedBy', 'approvedBy', 'orderLinks.purchaseOrder']);
        $user = $request->user();
        $service = app(InvoiceService::class);
        $erpGone = app(CancelledInErp::class)->applies($invoice);

        return view('invoices.show', [
            'invoice' => $invoice,
            'totals' => OpenAmount::totals($invoice),
            'erpGone' => $erpGone,
            'actions' => [
                'verify' => $user->can(Permissions::INVOICES_VERIFY) && in_array($invoice->status, [InvoiceStatus::RECEIVED, InvoiceStatus::RECOGNIZED], true),
                'submit' => $user->can(Permissions::INVOICES_VERIFY) && $invoice->status === InvoiceStatus::VERIFIED,
                'approve' => $user->can(Permissions::INVOICES_APPROVE) && $invoice->status === InvoiceStatus::AWAITING_APPROVAL && ! $user->isSamePersonAs($invoice->verifiedBy),
                'reject' => ($user->can(Permissions::INVOICES_VERIFY) || $user->can(Permissions::INVOICES_APPROVE)) && InvoiceStatus::canTransition($invoice->status, InvoiceStatus::REJECTED),
                'cancel' => $user->can(Permissions::INVOICES_VERIFY) && $erpGone,
            ],
            'requiresApproval' => $service->requiresApproval($invoice),
            'sumsOk' => $service->checkSums($invoice),
        ]);
    }

    public function verify(Request $request, Invoice $invoice, InvoiceService $service): RedirectResponse
    {
        $this->authorizeView($request, $invoice);
        abort_unless($request->user()->can(Permissions::INVOICES_VERIFY), 403);

        return $this->attempt(fn () => $service->verify($invoice, $request->user(), $request->input('reason')), $invoice, 'Obaveza provjerena.');
    }

    public function submit(Request $request, Invoice $invoice, InvoiceService $service): RedirectResponse
    {
        $this->authorizeView($request, $invoice);
        abort_unless($request->user()->can(Permissions::INVOICES_VERIFY), 403);

        return $this->attempt(fn () => $service->submitForApproval($invoice, $request->user()), $invoice, 'Poslano na odobrenje (ili odobreno automatski ako je ispod praga).');
    }

    public function approve(Request $request, Invoice $invoice, InvoiceService $service): RedirectResponse
    {
        $this->authorizeView($request, $invoice);
        abort_unless($request->user()->can(Permissions::INVOICES_APPROVE), 403);

        return $this->attempt(fn () => $service->approve($invoice, $request->user(), $request->input('reason')), $invoice, 'Obaveza odobrena i ušla u plan plaćanja.');
    }

    public function reject(Request $request, Invoice $invoice, InvoiceService $service): RedirectResponse
    {
        $this->authorizeView($request, $invoice);
        abort_unless($request->user()->can(Permissions::INVOICES_VERIFY) || $request->user()->can(Permissions::INVOICES_APPROVE), 403);
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return $this->attempt(fn () => $service->reject($invoice, $request->user(), $data['reason']), $invoice, 'Obaveza odbijena.');
    }

    /** Storno samo za fakturu koje u ERP-u više nema ili je tamo stornirana. */
    public function cancelGone(Request $request, Invoice $invoice, CancelledInErp $cancelled): RedirectResponse
    {
        $this->authorizeView($request, $invoice);
        abort_unless($request->user()->can(Permissions::INVOICES_VERIFY), 403);
        $data = $request->validate(['reason' => 'required|string|max:200']);

        return $this->attempt(fn () => $cancelled->cancel($invoice, $request->user(), $data['reason']), $invoice, 'Faktura je stornirana.');
    }

    private function attempt(callable $action, Invoice $invoice, string $success): RedirectResponse
    {
        try {
            $action();
        } catch (FourEyesViolation|InvoiceRuleViolation|InvalidTransition|ConcurrentModification $e) {
            return redirect()->route('invoices.show', $invoice)->with('error', $e->getMessage());
        }

        return redirect()->route('invoices.show', $invoice)->with('status', $success);
    }

    private function authorizeView(Request $request, Invoice $invoice): void
    {
        abort_unless($request->user()->can(Permissions::INVOICES_VIEW), 403);
        abort_unless($invoice->organization_id === $request->user()->organization_id, 404);
        $scope = Scope::forUser($request->user());
        abort_unless($scope->applyToInvoices(Invoice::query()->whereKey($invoice->id))->exists(), 404);
    }
}
