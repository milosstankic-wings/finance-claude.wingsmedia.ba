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

/**
 * Banke: računi i dug, izvodi s kontrolama, kretanje novca. Uvoz je idempotentan; prihvatanje bez kontrola samo uz razlog.
 */
class BankingController extends Controller
{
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
        foreach ($request->file('files') as $upload) {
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

    public function account(Request $request, BankAccount $account, CreditPosition $credit): View
    {
        abort_unless($request->user()->can(Permissions::BANK_VIEW), 403);
        abort_unless($account->organization_id === $request->user()->organization_id, 404);
        $from = $request->query('from', Carbon::now()->subDays(60)->toDateString());
        $to = $request->query('to', Carbon::now()->toDateString());
        $kind = $request->query('kind');

        return view('banking.account', [
            'account' => $account->load('bank'),
            'position' => $credit->forAccount($account, $to),
            'from' => $from,
            'to' => $to,
            'kind' => $kind,
            'transactions' => Transaction::with(['statement', 'transferLink'])->where('bank_account_id', $account->id)->whereDate('booked_on', '>=', $from)->whereDate('booked_on', '<=', $to)->when($kind, fn ($q) => $q->where('kind', $kind))->orderByDesc('booked_on')->orderByDesc('id')->paginate(100)->withQueryString(),
            'kinds' => Transaction::where('bank_account_id', $account->id)->distinct()->orderBy('kind')->pluck('kind'),
        ]);
    }

    private function authorizeStatement(Request $request, Statement $statement): void
    {
        abort_unless($request->user()->can(Permissions::BANK_VIEW), 403);
        abort_unless($statement->bankAccount?->organization_id === $request->user()->organization_id, 404);
    }
}
