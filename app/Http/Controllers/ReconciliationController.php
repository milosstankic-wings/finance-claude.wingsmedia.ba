<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Money\Money;
use App\Domain\Reconciliation\PaymentMatcher;
use App\Models\Invoice;
use App\Models\Transaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Uparivanje transakcija i faktura: prijedlozi se računaju uživo, knjiži se samo na klik ili kad je automatski kandidat jedinstven.
 */
class ReconciliationController extends Controller
{
    public function index(Request $request, PaymentMatcher $matcher): View
    {
        abort_unless($request->user()->can(Permissions::BANK_RECONCILE), 403);
        $orgId = $request->user()->organization_id;
        $status = $request->query('status', 'open');
        $query = Transaction::with(['bankAccount', 'statement'])->where('organization_id', $orgId)
            ->where('kind', 'external')
            ->when($status === 'open', fn ($q) => $q->whereIn('match_status', [PaymentMatcher::STATUS_UNMATCHED, PaymentMatcher::STATUS_SUGGESTED, PaymentMatcher::STATUS_PARTIAL]))
            ->when($status !== 'open' && $status !== 'all', fn ($q) => $q->where('match_status', $status))
            ->orderByDesc('booked_on')->orderByDesc('id');
        $transactions = $query->paginate(30)->withQueryString();
        $suggestions = [];
        foreach ($transactions as $t) {
            $suggestions[$t->id] = $matcher->isMatchable($t) ? $matcher->suggest($t)->take(4) : collect();
        }
        $counts = Transaction::where('organization_id', $orgId)->where('kind', 'external')->selectRaw('match_status, count(*) as c')->groupBy('match_status')->pluck('c', 'match_status');

        return view('banking.reconciliation', [
            'transactions' => $transactions,
            'suggestions' => $suggestions,
            'status' => $status,
            'counts' => $counts,
            'remaining' => fn (Transaction $t) => $matcher->remainingCapacity($t),
        ]);
    }

    public function run(Request $request, PaymentMatcher $matcher): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::BANK_RECONCILE), 403);
        $r = $matcher->run($request->user()->organization, $request->user());

        return redirect()->route('banking.reconciliation')->with('status', sprintf('Automatski upareno %d, prijedloga %d, bez kandidata %d, preskočeno %d.', $r['auto_matched'], $r['suggested'], $r['unmatched'], $r['skipped']));
    }

    public function apply(Request $request, Transaction $transaction, PaymentMatcher $matcher): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::BANK_RECONCILE), 403);
        abort_unless($transaction->organization_id === $request->user()->organization_id, 404);
        $data = $request->validate(['invoice_id' => 'required|integer', 'amount' => 'required|string', 'note' => 'nullable|string|max:255']);
        $invoice = Invoice::where('organization_id', $transaction->organization_id)->findOrFail($data['invoice_id']);
        $amount = Money::parse($data['amount']);
        if ($amount === null) {
            return back()->with('error', 'Iznos nije čitljiv. Unesi ga u formatu 1.234,56.');
        }
        try {
            $matcher->apply($transaction, $invoice, $amount, $request->user(), $data['note'] ?? 'potvrdio '.$request->user()->name);
        } catch (InvoiceRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', sprintf('Upareno: %s na fakturu %s.', Money::format($amount, $invoice->currency), $invoice->number));
    }

    public function ignore(Request $request, Transaction $transaction, PaymentMatcher $matcher): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::BANK_RECONCILE), 403);
        abort_unless($transaction->organization_id === $request->user()->organization_id, 404);
        $data = $request->validate(['reason' => 'required|string|min:3|max:255']);
        $matcher->ignore($transaction, $request->user(), $data['reason']);

        return back()->with('status', 'Transakcija označena kao „nije za fakturu“. Razlog je u auditu.');
    }
}
