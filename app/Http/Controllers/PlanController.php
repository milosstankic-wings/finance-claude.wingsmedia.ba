<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Access\Scope;
use App\Domain\Money\Money;
use App\Domain\Treasury\Calendar;
use App\Domain\Treasury\DecisionQueue;
use App\Domain\Treasury\PlanEventSync;
use App\Models\PlanEvent;
use App\Models\Scenario;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Plan novca: „koliko smijem potrošiti danas“, red odluka, 13 sedmica i 18 mjeseci. Odluke mijenjaju samo plan, nikad izvode.
 */
class PlanController extends Controller
{
    public function index(Request $request, DecisionQueue $queue, Calendar $calendar, PlanEventSync $sync): View|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless($request->user()->can(Permissions::PLAN_VIEW), 403);
        $user = $request->user();
        $org = $user->organization;
        $today = Carbon::now(config('treasury.timezone', 'Europe/Sarajevo'))->startOfDay();
        $scenarios = Scenario::where('organization_id', $org->id)->orderByDesc('is_default')->orderBy('code')->get();
        $scenario = $scenarios->firstWhere('code', $request->query('scenario')) ?? $scenarios->firstWhere('is_default', true) ?? $scenarios->first();
        abort_if($scenario === null, 404, 'Nema scenarija.');

        $sync->sync($org, $today);
        $decision = $queue->today($org, $scenario, $today);
        $spend = $decision['spend'];
        $scope = Scope::forUser($user);
        $visibleKinds = fn (array $item) => $scope->canSeePlanKind($item['source_type'] ?? '');

        $events = PlanEvent::with('partner')->where('organization_id', $org->id)->where(fn ($q) => $q->whereNull('scenario_id')->orWhere('scenario_id', $scenario->id))
            ->whereIn('status', ['planned', 'overdue', 'probable'])
            ->whereDate('expected_on', '>=', $today->toDateString())->whereDate('expected_on', '<=', $today->copy()->addDays(91)->toDateString())
            ->orderBy('expected_on')->orderByDesc('amount');
        $scope->applyToPlanEvents($events);
        $weeks = $spend->forecast ? $calendar->thirteenWeeks($spend->forecast) : [];

        if ($request->filled('export')) {
            return $this->export($request, $events, $weeks, $scope);
        }

        return view('plan.index', [
            'today' => $today,
            'scenario' => $scenario,
            'scenarios' => $scenarios,
            'spend' => $spend,
            'items' => array_values(array_filter($decision['items'], $visibleKinds)),
            'budget' => $decision['budget_bam'],
            'weeks' => $weeks,
            'months' => $spend->forecast ? $calendar->monthly($spend->forecast, 18) : [],
            'events' => $events->get(),
            'canDecide' => $user->can(Permissions::PLAN_EDIT),
        ]);
    }

    public function decide(Request $request, PlanEvent $event, DecisionQueue $queue): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::PLAN_EDIT), 403);
        abort_unless($event->organization_id === $request->user()->organization_id, 404);
        $data = $request->validate([
            'decision' => 'required|in:pay,postpone,partial,hold',
            'amount' => 'nullable|string',
            'new_date' => 'nullable|date|after:today',
            'reason' => 'nullable|string|max:255',
        ]);
        $today = Carbon::now(config('treasury.timezone', 'Europe/Sarajevo'))->startOfDay();
        $amount = isset($data['amount']) && $data['amount'] !== '' ? Money::parse($data['amount']) : null;
        if ($data['decision'] === 'partial' && $amount === null) {
            return back()->with('error', 'Za djelimično plaćanje unesi iznos u formatu 1.234,56.');
        }
        try {
            $queue->decide($event, $data['decision'], $request->user()->id, $today, $amount, isset($data['new_date']) ? Carbon::parse($data['new_date']) : null, $data['reason'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('plan.index', ['scenario' => $request->query('scenario')])->with('status', 'Odluka zabilježena u planu. Plaćanje se i dalje izvršava u banci, ne ovdje.');
    }

    private function export(Request $request, $events, array $weeks, Scope $scope): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $exporter = app(\App\Domain\Export\Exporter::class);
        $format = (string) $request->query('export');
        if ($request->query('what') === 'weeks') {
            return $exporter->stream('plan-13-sedmica', [
                ['key' => 'week_no', 'label' => 'Sedmica', 'type' => 'int'], ['key' => 'week_start', 'label' => 'Od'], ['key' => 'week_end', 'label' => 'Do'], ['key' => 'inflow', 'label' => 'Prilivi KM', 'type' => 'money'],
                ['key' => 'outflow', 'label' => 'Odlivi KM', 'type' => 'money'], ['key' => 'net', 'label' => 'Neto KM', 'type' => 'money'], ['key' => 'lowest_available', 'label' => 'Najniže raspoloživo KM', 'type' => 'money'], ['key' => 'lowest_date', 'label' => 'Dan'], ['key' => 'closing', 'label' => 'Kraj sedmice KM', 'type' => 'money'], ['key' => 'complete', 'label' => 'Potpuna'],
            ], array_map(fn ($w) => array_merge($w, ['complete' => $w['complete'] ? 'da' : 'ne']), $weeks), $format, $request->user(), ['scenario' => $request->query('scenario')], $scope->canSeePayroll);
        }
        $rows = $events->get()->map(fn ($e) => [
            'expected_on' => $e->expected_on, 'due_on' => $e->due_on, 'partner' => $e->partner?->name, 'title' => $e->title, 'kind' => $e->kind, 'amount' => $e->amount, 'currency' => $e->currency,
            'certainty' => $e->certainty, 'probable' => $e->is_probable ? 'da' : '', 'status' => $e->status, 'days_overdue' => $e->days_overdue,
        ]);
        abort_if($rows->contains(fn ($r) => $r['kind'] === 'payroll') && ! $scope->canExportSensitive, 403, 'Izvoz plana s platama traži pravo za osjetljive izvoze.');

        return $exporter->stream('plan-dogadjaji', [
            ['key' => 'expected_on', 'label' => 'Očekivano', 'type' => 'date'], ['key' => 'due_on', 'label' => 'Rok', 'type' => 'date'], ['key' => 'partner', 'label' => 'Partner'], ['key' => 'title', 'label' => 'Stavka'], ['key' => 'kind', 'label' => 'Vrsta'],
            ['key' => 'amount', 'label' => 'Iznos', 'type' => 'money'], ['key' => 'currency', 'label' => 'Valuta'], ['key' => 'certainty', 'label' => 'Sigurnost'], ['key' => 'probable', 'label' => 'Vjerovatno'], ['key' => 'status', 'label' => 'Status'], ['key' => 'days_overdue', 'label' => 'Kasni dana', 'type' => 'int'],
        ], $rows, $format, $request->user(), ['scenario' => $request->query('scenario')], $rows->contains(fn ($r) => $r['kind'] === 'payroll'));
    }
}
