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
    public function index(Request $request, DecisionQueue $queue, Calendar $calendar, PlanEventSync $sync): View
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

        return view('plan.index', [
            'today' => $today,
            'scenario' => $scenario,
            'scenarios' => $scenarios,
            'spend' => $spend,
            'items' => array_values(array_filter($decision['items'], $visibleKinds)),
            'budget' => $decision['budget_bam'],
            'weeks' => $spend->forecast ? $calendar->thirteenWeeks($spend->forecast) : [],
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
}
