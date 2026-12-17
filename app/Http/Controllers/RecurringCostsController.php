<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Access\Scope;
use App\Domain\Money\Money;
use App\Domain\Treasury\PayrollFromStatements;
use App\Domain\Treasury\RecurringCosts;
use App\Domain\Treasury\RecurringSuggestions;
use App\Models\Partner;
use App\Models\PlanEvent;
use App\Models\RecurringCost;
use App\Models\Transaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Fiksni troškovi: najam, rate, pretplate se unose ovdje; plate i doprinosi dolaze s izvoda i vidi ih samo ko ima pravo na plate. */
class RecurringCostsController extends Controller
{
    public function __construct(private readonly RecurringCosts $costs) {}

    public function index(Request $request, PayrollFromStatements $payroll, RecurringSuggestions $suggestions): View
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::PLAN_VIEW), 403);
        $today = $this->today();
        $this->costs->sync($user->organization, $today);
        $scope = Scope::forUser($user);
        $wages = null;
        if ($scope->canSeePayroll) {
            $payroll->sync($user->organization, $today);
            $wages = $payroll->history($user->organization, $today) + ['estimate' => $payroll->estimate($user->organization, $today)];
        }

        $all = RecurringCost::with(['amounts', 'partner'])->where('organization_id', $user->organization_id)->orderBy('name')->get();
        $visible = $all->filter(fn ($c) => $scope->canSeePlanKind($c->kind))->values();
        $events = $scope->applyToPlanEvents(PlanEvent::where('organization_id', $user->organization_id)->where('source_type', RecurringCost::class));
        $canEdit = $user->can(Permissions::PLAN_EDIT);
        $due = (clone $events)->whereIn('status', ['planned', 'overdue'])->whereDate('due_on', '<=', $today->copy()->addDays(31)->toDateString())->orderBy('due_on')->orderBy('id')->get();

        return view('recurring.index', [
            'today' => $today,
            'active' => $visible->filter(fn ($c) => $c->isActiveOn($today))->values(),
            'ended' => $visible->reject(fn ($c) => $c->isActiveOn($today))->values(),
            'hidden' => $all->count() > $visible->count() || $wages === null,
            'wages' => $wages,
            'monthly' => $this->withWages($this->costs->monthly($visible, $today), $wages),
            'due' => $due,
            'candidates' => $canEdit && $scope->canSeeBank ? $due->mapWithKeys(fn ($e) => [$e->id => $this->costs->candidates($e)]) : collect(),
            // prijedlozi su plaćanja s izvoda, pa ih vidi samo ko vidi banku
            'suggestions' => $canEdit && $scope->canSeeBank ? $suggestions->list($user->organization, $today)->filter(fn ($s) => $scope->canSeePlanKind($s['kind']))->values() : collect(),
            'paid' => (clone $events)->where('status', 'realized')->orderByDesc('due_on')->limit(15)->get(),
            'covered' => (clone $events)->where('status', 'cancelled')->where('note', 'like', 'Stigla faktura%')->orderByDesc('due_on')->limit(10)->get(),
            'kinds' => array_filter(RecurringCosts::KINDS, fn ($k) => $scope->canSeePlanKind($k), ARRAY_FILTER_USE_KEY),
            'partners' => $canEdit ? Partner::where('organization_id', $user->organization_id)->where('is_supplier', true)->orderBy('name')->get(['id', 'name']) : collect(),
            'costs' => $this->costs,
            'canEdit' => $canEdit,
        ]);
    }

    public function store(Request $request, RecurringSuggestions $suggestions): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::PLAN_EDIT), 403);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'kind' => ['required', Rule::in(array_keys(RecurringCosts::KINDS))],
            'amount' => 'nullable|string|max:30',
            'currency' => ['required', Rule::in(RecurringCosts::CURRENCIES)],
            'interval_months' => ['required', 'integer', Rule::in(array_keys(RecurringCosts::INTERVALS))],
            'first_due_on' => ['required', 'date', 'after_or_equal:'.$this->today()->subDays(31)->toDateString(), 'before_or_equal:'.$this->today()->addYears(2)->toDateString()],
            'partner_id' => ['nullable', 'required_if:arrives_as_invoice,1', Rule::exists('partners', 'id')->where('organization_id', $user->organization_id)],
            'note' => 'nullable|string|max:255',
            'suggestion_key' => 'nullable|string|size:64',
        ], [
            'partner_id.required_if' => 'Ako za ovaj trošak stiže faktura, izaberi dobavljača da bi se prepoznala.',
            'first_due_on.after_or_equal' => 'Prvo dospijeće može biti najviše mjesec dana unazad; starije obaveze unesi kao fakturu.',
        ]);
        abort_unless(Scope::forUser($user)->canSeePlanKind($data['kind']), 403);
        $this->costs->create($user->organization, [
            'name' => $data['name'], 'kind' => $data['kind'], 'currency' => $data['currency'], 'interval_months' => (int) $data['interval_months'],
            'first_due_on' => Carbon::parse($data['first_due_on'])->toDateString(), 'amount' => $this->amount($data['amount'] ?? null), 'partner_id' => $data['partner_id'] ?? null,
            'is_estimate' => $request->boolean('is_estimate'), 'arrives_as_invoice' => $request->boolean('arrives_as_invoice'), 'note' => $data['note'] ?? null,
        ], $user);
        if (isset($data['suggestion_key'])) {
            $suggestions->decide($user->organization, $data['suggestion_key'], 'accepted', $user->id);
        }
        $this->costs->sync($user->organization, $this->today());

        return redirect()->route('recurring.index')->with('status', 'Trošak je unesen i nalazi se u planu.');
    }

    /** Prijedlog iz izvoda nije fiksni trošak: ne nudi ga ponovo. */
    public function dismissSuggestion(Request $request, RecurringSuggestions $suggestions): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can(Permissions::PLAN_EDIT) && Scope::forUser($user)->canSeeBank, 403);
        $data = $request->validate(['suggestion_key' => 'required|string|size:64']);
        $suggestions->decide($user->organization, $data['suggestion_key'], 'dismissed', $user->id);

        return back()->with('status', 'Prijedlog je uklonjen.');
    }

    public function amountChange(Request $request, RecurringCost $cost): RedirectResponse
    {
        $this->authorizeCost($request, $cost);
        $data = $request->validate(['amount' => 'required|string|max:30', 'valid_from' => 'required|date', 'reason' => 'nullable|string|max:255']);
        $this->costs->changeAmount($cost, $this->amount($data['amount']), Carbon::parse($data['valid_from']), $request->user(), $data['reason'] ?? null);
        $this->costs->sync($request->user()->organization, $this->today());

        return back()->with('status', 'Novi iznos važi za dospijeća od '.Carbon::parse($data['valid_from'])->format('d.m.Y').'.');
    }

    public function end(Request $request, RecurringCost $cost): RedirectResponse
    {
        $this->authorizeCost($request, $cost);
        $data = $request->validate(['ends_on' => 'required|date', 'reason' => 'nullable|string|max:255']);
        $this->costs->end($cost, Carbon::parse($data['ends_on']), $request->user(), $data['reason'] ?? null);
        $this->costs->sync($request->user()->organization, $this->today());

        return back()->with('status', 'Trošak se završava '.Carbon::parse($data['ends_on'])->format('d.m.Y').'; kasnija dospijeća su uklonjena iz plana.');
    }

    public function paid(Request $request, PlanEvent $event): RedirectResponse
    {
        $this->authorizeEvent($request, $event);
        abort_unless(in_array($event->status, ['planned', 'overdue'], true), 409);
        $request->validate(['transaction_id' => 'nullable|integer']);
        $transaction = null;
        if ($request->filled('transaction_id')) {
            abort_unless($request->user()->can(Permissions::BANK_VIEW), 403);
            $transaction = Transaction::where('organization_id', $event->organization_id)->findOrFail($request->integer('transaction_id'));
        }
        try {
            $this->costs->markPaid($event, $request->user(), $transaction);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Označeno kao plaćeno.');
    }

    public function undo(Request $request, PlanEvent $event): RedirectResponse
    {
        $this->authorizeEvent($request, $event);
        abort_unless($event->status === 'realized', 409);
        $this->costs->undoPaid($event, $request->user());
        $this->costs->sync($request->user()->organization, $this->today());

        return back()->with('status', 'Dospijeće je vraćeno u plan.');
    }

    private function withWages(array $monthly, ?array $wages): array
    {
        foreach ($wages['estimate'] ?? [] as $part => $estimate) {
            if ($estimate !== null) {
                $monthly['by_kind'][$part] = $estimate['amount'];
                $monthly['total'] = Money::add($monthly['total'], $estimate['amount']);
            }
        }
        uasort($monthly['by_kind'], fn ($a, $b) => Money::cmp($b, $a));

        return $monthly;
    }

    private function amount(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        $amount = Money::parse($text);
        if ($amount === null || Money::cmp($amount, '0') <= 0) {
            throw ValidationException::withMessages(['amount' => 'Iznos unesi kao pozitivan broj, na primjer 1.234,56.']);
        }

        return $amount;
    }

    private function authorizeCost(Request $request, RecurringCost $cost): void
    {
        abort_unless($request->user()->can(Permissions::PLAN_EDIT) && Scope::forUser($request->user())->canSeePlanKind($cost->kind), 403);
        abort_unless($cost->organization_id === $request->user()->organization_id, 404);
    }

    private function authorizeEvent(Request $request, PlanEvent $event): void
    {
        abort_unless($request->user()->can(Permissions::PLAN_EDIT) && Scope::forUser($request->user())->canSeePlanKind($event->kind), 403);
        abort_unless($event->organization_id === $request->user()->organization_id && $event->source_type === RecurringCost::class, 404);
    }

    private function today(): Carbon
    {
        return \App\Support\LocalDay::today();
    }
}
