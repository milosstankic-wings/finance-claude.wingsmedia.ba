<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Partners\PartnerService;
use App\Models\Partner;
use App\Models\PartnerBankAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Računi partnera: promjena računa dobavljača se potvrđuje drugim kanalom (telefon, poznati kontakt), nikad mejlom.
 * Potvrđuje druga osoba od one koja je unijela (četiri oka, pravilo u PartnerService).
 */
class PartnerAccountsController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->can(Permissions::INVOICES_VIEW), 403);
        $orgId = $request->user()->organization_id;
        $status = $request->query('status', PartnerBankAccount::STATUS_UNVERIFIED);
        $accounts = PartnerBankAccount::with(['partner', 'enteredBy', 'verifiedBy', 'sourceDocument'])
            ->whereHas('partner', fn ($q) => $q->where('organization_id', $orgId))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->withCount(['invoices as open_invoices_count' => fn ($q) => $q->whereIn('status', array_merge(InvoiceStatus::OPEN_FOR_PAYMENT, [InvoiceStatus::VERIFIED, InvoiceStatus::AWAITING_APPROVAL]))])
            ->orderByRaw("case status when 'unverified' then 0 when 'verified' then 1 else 2 end")->orderByDesc('id')->get();
        $counts = PartnerBankAccount::whereHas('partner', fn ($q) => $q->where('organization_id', $orgId))->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $previous = [];
        foreach ($accounts as $a) {
            $previous[$a->id] = PartnerBankAccount::where('partner_id', $a->partner_id)->where('id', '!=', $a->id)->whereIn('status', [PartnerBankAccount::STATUS_VERIFIED, PartnerBankAccount::STATUS_REPLACED])->orderByDesc('version')->first();
        }

        return view('invoices.partner-accounts', [
            'accounts' => $accounts,
            'counts' => $counts,
            'status' => $status,
            'previous' => $previous,
            'canVerify' => $request->user()->can(Permissions::INVOICES_APPROVE),
            'canEnter' => $request->user()->can(Permissions::INVOICES_ENTER),
            'partners' => Partner::where('organization_id', $orgId)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, PartnerService $partners): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::INVOICES_ENTER), 403);
        $data = $request->validate(['partner_id' => 'required|integer', 'iban' => 'nullable|string|max:40', 'account_number' => 'nullable|string|max:40', 'bank_name' => 'nullable|string|max:120', 'currency' => 'nullable|in:BAM,EUR,USD']);
        $partner = Partner::where('organization_id', $request->user()->organization_id)->findOrFail($data['partner_id']);
        try {
            $account = $partners->registerBankAccount($partner, $data['iban'] ?? null, $request->user(), array_filter(['account_number' => $data['account_number'] ?? null, 'bank_name' => $data['bank_name'] ?? null, 'currency' => $data['currency'] ?? null]));
        } catch (InvoiceRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('invoices.partner-accounts')->with('status', 'Račun '.($account->iban ?? $account->account_number).' za '.$partner->name.' unesen kao nepotvrđen. Potvrđuje druga osoba nakon provjere drugim kanalom.');
    }

    public function verify(Request $request, PartnerBankAccount $account, PartnerService $partners): RedirectResponse
    {
        $this->authorize($request, $account, Permissions::INVOICES_APPROVE);
        $data = $request->validate(['reason' => 'required|string|min:5|max:255']);
        try {
            $partners->verifyBankAccount($account, $request->user(), $data['reason']);
        } catch (InvoiceRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }
        if ($request->boolean('retire_previous')) {
            PartnerBankAccount::where('partner_id', $account->partner_id)->where('id', '!=', $account->id)->where('status', PartnerBankAccount::STATUS_VERIFIED)
                ->each(fn ($old) => $partners->retireBankAccount($old, $request->user(), 'Zamijenjen računom v'.$account->version.': '.$data['reason']));
        }

        return back()->with('status', 'Račun potvrđen. Način provjere je zabilježen u auditu.');
    }

    public function reject(Request $request, PartnerBankAccount $account, PartnerService $partners): RedirectResponse
    {
        $this->authorize($request, $account, Permissions::INVOICES_APPROVE);
        $data = $request->validate(['reason' => 'required|string|min:5|max:255']);
        $partners->rejectBankAccount($account, $request->user(), $data['reason']);

        return back()->with('status', 'Račun odbijen. Obaveze s tim računom ne idu na plaćanje.');
    }

    public function retire(Request $request, PartnerBankAccount $account, PartnerService $partners): RedirectResponse
    {
        $this->authorize($request, $account, Permissions::INVOICES_APPROVE);
        $data = $request->validate(['reason' => 'required|string|min:5|max:255']);
        $partners->retireBankAccount($account, $request->user(), $data['reason']);

        return back()->with('status', 'Račun povučen iz upotrebe; historija ostaje.');
    }

    private function authorize(Request $request, PartnerBankAccount $account, string $permission): void
    {
        abort_unless($request->user()->can($permission), 403);
        abort_unless($account->partner?->organization_id === $request->user()->organization_id, 404);
    }
}
