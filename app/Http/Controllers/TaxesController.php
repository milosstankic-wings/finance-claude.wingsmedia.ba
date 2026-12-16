<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Tax\TaxCalendar;
use App\Models\TaxObligation;
use App\Models\TaxRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Porezi: kalendar s procjenom aplikacije i potvrdom knjigovođe; pravila (stope, rokovi) s datumom važenja. */
class TaxesController extends Controller
{
    public function index(Request $request, TaxCalendar $calendar): View
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::TAX_VIEW), 403);
        $today = Carbon::today('Europe/Sarajevo');
        $calendar->refresh($user->organization, $today);
        $obligations = $calendar->upcoming($user->organization, $today);

        return view('taxes.index', [
            'today' => $today,
            'open' => $obligations->filter(fn ($o) => $o->status !== 'paid')->sortBy('due_on')->values(),
            'paid' => $obligations->where('status', 'paid')->sortByDesc('period_start')->take(24)->values(),
            'rules' => TaxRule::where('organization_id', $user->organization_id)->orderBy('kind')->orderByDesc('valid_from')->get(),
            'kinds' => TaxCalendar::KINDS,
            'canConfirm' => $user->can(Permissions::TAX_CONFIRM),
        ]);
    }

    public function confirm(Request $request, TaxObligation $obligation, TaxCalendar $calendar): RedirectResponse
    {
        $this->authorizeObligation($request, $obligation);
        $data = $request->validate(['confirmed_amount' => 'nullable|regex:/^-?\d{1,13}([.,]\d{1,2})?$/', 'note' => 'nullable|string|max:255']);
        $amount = isset($data['confirmed_amount']) && $data['confirmed_amount'] !== '' ? str_replace(',', '.', $data['confirmed_amount']) : null;
        $calendar->confirm($obligation, $amount, $request->user(), $data['note'] ?? null);
        $calendar->syncPlan($request->user()->organization, Carbon::today('Europe/Sarajevo'));

        return back()->with('status', $amount === null ? 'Potvrda uklonjena; vrijedi procjena.' : 'Iznos potvrđen i ušao u plan.');
    }

    public function paid(Request $request, TaxObligation $obligation, TaxCalendar $calendar): RedirectResponse
    {
        $this->authorizeObligation($request, $obligation);
        $data = $request->validate(['note' => 'nullable|string|max:255']);
        try {
            $calendar->markPaid($obligation, $request->user(), null, $data['note'] ?? null);
        } catch (InvoiceRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Označeno kao plaćeno; događaj u planu je realizovan.');
    }

    public function rule(Request $request, TaxCalendar $calendar): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::TAX_CONFIRM), 403);
        $data = $request->validate([
            'kind' => 'required|in:'.implode(',', array_keys(TaxCalendar::KINDS)), 'valid_from' => 'required|date',
            'rate' => 'nullable|regex:/^\d{1,3}([.,]\d{1,4})?$/', 'fixed_amount' => 'nullable|regex:/^\d{1,13}([.,]\d{1,2})?$/',
            'due_day' => 'required|integer|min:1|max:31', 'due_month_offset' => 'required|integer|min:0|max:12', 'reason' => 'nullable|string|max:255',
        ]);
        $num = fn ($v) => isset($v) && $v !== '' ? str_replace(',', '.', $v) : null;
        $calendar->setRule($user->organization, $data['kind'], Carbon::parse($data['valid_from']), [
            'rate' => $num($data['rate'] ?? null), 'fixed_amount' => $num($data['fixed_amount'] ?? null), 'due_day' => (int) $data['due_day'], 'due_month_offset' => (int) $data['due_month_offset'],
        ], $user, $data['reason'] ?? null);
        $calendar->refresh($user->organization, Carbon::today('Europe/Sarajevo'));

        return back()->with('status', 'Pravilo zabilježeno od '.Carbon::parse($data['valid_from'])->format('d.m.Y').'; procjene osvježene.');
    }

    private function authorizeObligation(Request $request, TaxObligation $obligation): void
    {
        abort_unless($request->user()->can(Permissions::TAX_CONFIRM), 403);
        abort_unless($obligation->organization_id === $request->user()->organization_id, 404);
    }
}
