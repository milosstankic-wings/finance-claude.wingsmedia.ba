<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Banking\CashflowSummary;
use App\Domain\Banking\CreditPosition;
use App\Domain\Banking\ImportException;
use App\Domain\Banking\Parsers\ParseException;
use App\Domain\Banking\StatementImportService;
use App\Domain\Banking\TransferMatcher;
use App\Domain\Documents\FileIntake;
use App\Domain\Documents\IntakeException;
use App\Models\BankAccount;
use App\Models\Statement;
use App\Models\StoredFile;
use App\Models\Transaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Banke: računi i dug, izvodi s kontrolama, kretanje novca. Uvoz je idempotentan; prihvatanje bez kontrola samo uz razlog.
 */
class BankingController extends Controller
{
    public const MANUAL_KINDS = ['external' => 'obično plaćanje', 'payroll' => 'plata', 'payroll_contrib' => 'doprinosi na plate'];

    public function index(Request $request, CreditPosition $credit): View
    {
        abort_unless($request->user()->can(Permissions::BANK_VIEW), 403);
        $orgId = $request->user()->organization_id;
        $asOf = Carbon::now(config('treasury.timezone', 'Europe/Sarajevo'))->toDateString();
        $accounts = BankAccount::with('bank')->where('organization_id', $orgId)->where('is_active', true)->orderBy('bank_id')->orderBy('currency')->get()
            ->map(fn ($a) => ['account' => $a, 'position' => $credit->forAccount($a, $asOf)]);
        $monthStart = Carbon::parse($asOf)->startOfMonth()->toDateString();
        $prevStart = Carbon::parse($asOf)->subMonthNoOverflow()->startOfMonth()->toDateString();
        $prevEnd = Carbon::parse($asOf)->subMonthNoOverflow()->endOfMonth()->toDateString();

        return view('banking.index', [
            'asOf' => $asOf,
            'accounts' => $accounts,
            'debt' => $credit->organizationDebt($orgId, $asOf),
            'statements' => Statement::with(['bankAccount.bank', 'importer'])->whereHas('bankAccount', fn ($q) => $q->where('organization_id', $orgId))->orderByDesc('statement_date')->orderByDesc('id')->limit(30)->get(),
            'review' => Statement::with('bankAccount')->whereHas('bankAccount', fn ($q) => $q->where('organization_id', $orgId))->where('status', Statement::STATUS_NEEDS_REVIEW)->orderBy('statement_date')->get(),
            'cashflow' => ['this' => CashflowSummary::consolidated($orgId, $monthStart, $asOf), 'prev' => CashflowSummary::consolidated($orgId, $prevStart, $prevEnd)],
            'periods' => ['this' => Carbon::parse($monthStart)->format('m/Y'), 'prev' => Carbon::parse($prevStart)->format('m/Y')],
            'canImport' => $request->user()->can(Permissions::BANK_IMPORT),
        ]);
    }

    public function import(Request $request, FileIntake $intake, TransferMatcher $matcher): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::BANK_IMPORT), 403);
        $request->validate(['files' => 'required|array|min:1|max:40', 'files.*' => 'file|max:20480', 'account_id' => 'nullable|exists:bank_accounts,id']);
        $user = $request->user();
        $hint = $request->input('account_id') ? BankAccount::where('organization_id', $user->organization_id)->find($request->input('account_id')) : null;
        $service = StatementImportService::make();
        $ok = [];
        $problems = [];
        $uploads = $request->file('files');
        $order = $service->importOrder(array_map(fn ($u) => $u->getRealPath(), $uploads), array_map(fn ($u) => $u->getClientOriginalName(), $uploads));
        foreach ($order as $key) {
            $upload = $uploads[$key];
            $name = $upload->getClientOriginalName();
            try {
                $stored = $intake->store($upload, $user->organization, $user, 'bank_statement');
                if ($stored->quarantine_status === StoredFile::QUARANTINE_REJECTED) {
                    $problems[] = "$name: ".$stored->quarantine_note;

                    continue;
                }
                $statement = $service->import($stored, $hint, $user, 'upload');
                $ok[] = sprintf('%s: izvod br. %s (%s) → %s', $name, $statement->statement_number, $statement->bankAccount->name, ['accepted' => 'prihvaćen', 'needs_review' => 'na provjeri', 'duplicate' => 'već postoji'][$statement->import_outcome] ?? $statement->status);
            } catch (IntakeException|ImportException|ParseException $e) {
                $problems[] = "$name: ".$e->getMessage();
            }
        }
        if ($ok) {
            $matcher->match($user->organization_id);
        }
        $r = redirect()->route('banking.index');
        if ($ok) {
            $r->with('status', implode(' ', $ok));
        }
        if ($problems) {
            $r->with('warning', implode(' ', $problems));
        }

        return $r;
    }

    public function statement(Request $request, Statement $statement): View
    {
        $this->authorizeStatement($request, $statement);
        $statement->load(['bankAccount.bank', 'importer', 'acceptor', 'file', 'transactions' => fn ($q) => $q->orderBy('booked_on')->orderBy('id')]);
        $previous = Statement::where('bank_account_id', $statement->bank_account_id)->where('status', Statement::STATUS_ACCEPTED)->where('statement_date', '<', $statement->statement_date)->orderByDesc('statement_date')->first();

        return view('banking.statement', [
            'statement' => $statement,
            'previous' => $previous,
            'canAccept' => $request->user()->can(Permissions::BANK_RECONCILE) && $statement->status === Statement::STATUS_NEEDS_REVIEW,
        ]);
    }

    public function accept(Request $request, Statement $statement): RedirectResponse
    {
        $this->authorizeStatement($request, $statement);
        abort_unless($request->user()->can(Permissions::BANK_RECONCILE), 403);
        $data = $request->validate(['reason' => 'required|string|min:5|max:255']);
        try {
            StatementImportService::make()->accept($statement, $request->user(), true);
        } catch (ImportException $e) {
            return back()->with('error', $e->getMessage());
        }
        app(\App\Domain\Audit\Audit::class)->record('statement.force_accepted', $statement, null, ['reason' => $data['reason']], $data['reason']);

        return redirect()->route('banking.statement', $statement)->with('status', 'Izvod prihvaćen uz razlog. Zabilježeno u audit.');
    }

    /** Ručno određena vrsta: pravila je više ne mijenjaju. Uparene i povezane transakcije se prvo moraju razvezati. */
    public function setKind(Request $request, Transaction $transaction): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::BANK_RECONCILE), 403);
        abort_unless($transaction->organization_id === $request->user()->organization_id, 404);
        $data = $request->validate(['kind' => 'required|in:'.implode(',', array_keys(self::MANUAL_KINDS))]);
        if ($transaction->transfer_link_id !== null || ! in_array($transaction->match_status, ['unmatched', 'suggested'], true)) {
            return back()->with('error', 'Transakcija je već uparena, pa se vrsta ne može promijeniti.');
        }
        $old = $transaction->only(['kind', 'classified_by']);
        $transaction->forceFill(['kind' => $data['kind'], 'flow_class' => \App\Domain\Banking\TransactionClassifier::KIND_FLOW[$data['kind']], 'classified_by' => 'user', 'match_status' => 'unmatched'])->save();
        app(\App\Domain\Audit\Audit::class)->record('transaction.kind_changed', $transaction, $old, $transaction->only(['kind', 'classified_by']), null, $request->user()->id);

        return back()->with('status', 'Vrsta transakcije: '.self::MANUAL_KINDS[$data['kind']].'.');
    }

    public function account(Request $request, BankAccount $account, CreditPosition $credit): View|StreamedResponse
    {
        abort_unless($request->user()->can(Permissions::BANK_VIEW), 403);
        abort_unless($account->organization_id === $request->user()->organization_id, 404);
        $from = $request->query('from', Carbon::now()->subDays(60)->toDateString());
        $to = $request->query('to', Carbon::now()->toDateString());
        $kind = $request->query('kind');
        $transactions = Transaction::with(['statement', 'transferLink'])->where('bank_account_id', $account->id)->whereDate('booked_on', '>=', $from)->whereDate('booked_on', '<=', $to)->when($kind, fn ($q) => $q->where('kind', $kind))->orderByDesc('booked_on')->orderByDesc('id');

        if ($request->filled('export')) {
            abort_unless($request->user()->can(Permissions::EXPORT_SENSITIVE), 403, 'Izvoz bankovnih transakcija traži pravo za osjetljive izvoze.');

            return app(\App\Domain\Export\Exporter::class)->stream('transakcije-'.$account->name, [
                ['key' => 'booked_on', 'label' => 'Datum', 'type' => 'date'], ['key' => 'value_date', 'label' => 'Valuta datum', 'type' => 'date'], ['key' => 'counterparty_name', 'label' => 'Partner'], ['key' => 'counterparty_account', 'label' => 'Račun partnera'],
                ['key' => 'description', 'label' => 'Opis'], ['key' => 'reference', 'label' => 'Referenca'], ['key' => 'amount', 'label' => 'Iznos', 'type' => 'money'], ['key' => 'currency', 'label' => 'Valuta'], ['key' => 'amount_bam', 'label' => 'KM', 'type' => 'money'],
                ['key' => 'kind', 'label' => 'Vrsta'], ['key' => 'match_status', 'label' => 'Uparivanje'], ['key' => 'statement', 'label' => 'Izvod'],
            ], (clone $transactions)->limit(10000)->get()->map(fn ($t) => [
                'booked_on' => $t->booked_on, 'value_date' => $t->value_date, 'counterparty_name' => $t->counterparty_name, 'counterparty_account' => $t->counterparty_account, 'description' => $t->description, 'reference' => $t->reference,
                'amount' => $t->amount, 'currency' => $t->currency, 'amount_bam' => $t->amount_bam, 'kind' => $t->kind, 'match_status' => $t->match_status, 'statement' => $t->statement?->statement_number,
            ]), (string) $request->query('export'), $request->user(), ['account' => $account->id, 'from' => $from, 'to' => $to, 'kind' => $kind], true);
        }

        return view('banking.account', [
            'account' => $account->load('bank'),
            'position' => $credit->forAccount($account, $to),
            'from' => $from,
            'to' => $to,
            'kind' => $kind,
            'transactions' => $transactions->paginate(100)->withQueryString(),
            'canSetKind' => $request->user()->can(Permissions::BANK_RECONCILE),
            'manualKinds' => self::MANUAL_KINDS,
            'kinds' => Transaction::where('bank_account_id', $account->id)->distinct()->orderBy('kind')->pluck('kind'),
        ]);
    }

    private function authorizeStatement(Request $request, Statement $statement): void
    {
        abort_unless($request->user()->can(Permissions::BANK_VIEW), 403);
        abort_unless($statement->bankAccount?->organization_id === $request->user()->organization_id, 404);
    }
}
