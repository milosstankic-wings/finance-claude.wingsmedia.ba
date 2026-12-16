<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Access\Scope;
use App\Domain\Export\Exporter;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Receivables\Aging;
use App\Domain\Receivables\PaymentTerms;
use App\Domain\Receivables\Promises;
use App\Models\Invoice;
use App\Models\Partner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Naplata: kupci po danima kašnjenja, obećane uplate, limit kupca. Prodaja vidi samo svoje kupce. */
class ReceivablesController extends Controller
{
    public function index(Request $request, Aging $aging, Exporter $exporter): View|StreamedResponse
    {
        $user = $request->user();
        abort_unless($user->canAny([Permissions::RECEIVABLES_VIEW_ALL, Permissions::RECEIVABLES_VIEW_ASSIGNED, Permissions::INVOICES_VIEW]), 403);
        $scope = Scope::forUser($user);
        $today = \App\Support\LocalDay::today();
        $currency = $request->query('currency') ?: null;
        $data = $aging->build($user->organization, $scope, $today, $currency);

        if ($request->filled('export')) {
            $rows = $data['invoices']->map(fn (Invoice $i) => [
                'partner' => $i->partner?->name, 'number' => $i->number, 'issue_date' => $i->issue_date, 'due_date' => $i->due_date,
                'days' => $i->days_overdue, 'bucket' => Aging::BUCKETS[$i->aging_bucket], 'currency' => $i->currency, 'open' => $i->open_amount,
                'promised_on' => $i->promised_on, 'note' => $i->promise_note, 'owner' => $i->partner?->owner?->name, 'status' => InvoiceStatus::LABELS[$i->status] ?? $i->status,
            ])->all();

            return $exporter->stream('naplata', [
                ['key' => 'partner', 'label' => 'Kupac'], ['key' => 'number', 'label' => 'Faktura'], ['key' => 'issue_date', 'label' => 'Datum', 'type' => 'date'],
                ['key' => 'due_date', 'label' => 'Dospijeće', 'type' => 'date'], ['key' => 'days', 'label' => 'Dana kašnjenja', 'type' => 'int'], ['key' => 'bucket', 'label' => 'Razred'],
                ['key' => 'currency', 'label' => 'Valuta'], ['key' => 'open', 'label' => 'Otvoreno', 'type' => 'money'], ['key' => 'promised_on', 'label' => 'Obećano', 'type' => 'date'],
                ['key' => 'note', 'label' => 'Napomena'], ['key' => 'owner', 'label' => 'Odgovoran'], ['key' => 'status', 'label' => 'Status'],
            ], $rows, (string) $request->query('export'), $user, ['currency' => $currency]);
        }

        return view('receivables.index', [
            'customers' => $data['customers'],
            'totals' => $data['totals'],
            'invoices' => $data['invoices'],
            'today' => $today,
            'currency' => $currency,
            'currencies' => Invoice::where('organization_id', $user->organization_id)->where('direction', 'receivable')->distinct()->orderBy('currency')->pluck('currency'),
            'canPromise' => $user->canAny([Permissions::RECEIVABLES_PROMISES, Permissions::RECEIVABLES_VIEW_ALL]),
            'canLimit' => $user->can(Permissions::RECEIVABLES_VIEW_ALL),
        ]);
    }

    public function promise(Request $request, Invoice $invoice, Promises $promises): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->canAny([Permissions::RECEIVABLES_PROMISES, Permissions::RECEIVABLES_VIEW_ALL]), 403);
        abort_unless(Scope::forUser($user)->applyToInvoices(Invoice::where('id', $invoice->id))->exists(), 404);
        $data = $request->validate(['promised_on' => 'nullable|date', 'note' => 'nullable|string|max:255']);
        try {
            $promises->promise($invoice, isset($data['promised_on']) ? Carbon::parse($data['promised_on']) : null, $data['note'] ?? null, $user);
        } catch (InvoiceRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', isset($data['promised_on']) ? 'Obećana uplata zabilježena.' : 'Obećanje uklonjeno.');
    }

    public function limit(Request $request, Partner $partner, Promises $promises, PaymentTerms $terms): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::RECEIVABLES_VIEW_ALL), 403);
        abort_unless($partner->organization_id === $user->organization_id, 404);
        $data = $request->validate(['credit_limit' => 'nullable|regex:/^\d{1,13}([.,]\d{1,2})?$/', 'payment_terms_days' => 'nullable|integer|min:0|max:365', 'customer_kind' => 'nullable|in:regular,tender,public,guarantee', 'reason' => 'nullable|string|max:255']);
        $limit = isset($data['credit_limit']) && $data['credit_limit'] !== '' ? str_replace(',', '.', $data['credit_limit']) : null;
        $promises->setLimit($partner, $limit, $data['customer_kind'] ?? null, $user, $data['reason'] ?? null);

        if ($request->has('payment_terms_days')) {
            $terms->set($partner, isset($data['payment_terms_days']) ? (int) $data['payment_terms_days'] : null, $user);
        }

        return back()->with('status', 'Limit, rok i vrsta kupca zabilježeni.');
    }
}
