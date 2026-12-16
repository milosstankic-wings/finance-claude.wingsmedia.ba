<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use App\Models\Organization;
use App\Models\PaymentDecision;
use App\Models\PlanEvent;
use App\Models\Scenario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * „Danas za odluku“ (codex 4.3): partner, rok, posljedica odgode, preostalo, predloženo plaćanje, saldo poslije i razlog.
 * Ručna odluka samo mijenja plan, nikad ne izvršava nalog.
 */
class DecisionQueue
{
    public function __construct(
        private readonly SpendToday $spendToday,
        private readonly FxConverter $fx,
    ) {}

    /**
     * @return array{spend: SpendTodayResult, items: list<array>, budget_bam: ?string}
     */
    public function today(Organization $organization, Scenario $scenario, Carbon $today): array
    {
        $today = $today->copy()->startOfDay();
        $lookahead = (int) config('treasury.decision_lookahead_days', 3);
        $spend = $this->spendToday->calculate($organization, $scenario, $today);
        $budget = $spend->maxAmountBam; // null kad nije moguće potvrditi: tada se ništa ne predlaže kao sigurno
        $remainingBudget = $budget;

        $events = PlanEvent::query()
            ->with('partner')
            ->where('organization_id', $organization->id)
            ->where('amount', '<', 0)
            ->whereIn('status', ['planned', 'overdue'])
            ->where(fn ($q) => $q->where('scenario_id', $scenario->id)->orWhereNull('scenario_id'))
            ->where(fn ($q) => $q->where('expected_on', '<=', $today->copy()->addDays($lookahead)->toDateString())
                ->orWhere('due_on', '<=', $today->copy()->addDays($lookahead)->toDateString()))
            ->get()
            ->sortBy([
                fn ($a, $b) => $b->days_overdue <=> $a->days_overdue,
                fn ($a, $b) => ($a->due_on?->toDateString() ?? $a->expected_on->toDateString()) <=> ($b->due_on?->toDateString() ?? $b->expected_on->toDateString()),
                fn ($a, $b) => $a->id <=> $b->id,
            ])
            ->values();

        $availableToday = $spend->forecast?->firstDay()['consolidated']['available'] ?? null;
        $items = [];
        foreach ($events as $event) {
            $remaining = Money::abs($event->amount);
            $remainingBam = $this->fx->toBam($remaining, $event->currency, $today);
            $due = $event->due_on ? Carbon::parse($event->due_on) : null;
            $daysLate = $due && $due->lt($today) ? (int) $due->diffInDays($today) : 0;
            $daysUntil = $due && $due->gte($today) ? (int) $today->diffInDays($due) : null;

            $consequence = match (true) {
                $daysLate > 0 => sprintf('Kasni %d dana; svaki dan odgode produžava kašnjenje prema partneru', $daysLate),
                $daysUntil === 0 => 'Dospijeva danas; odgoda znači kašnjenje od sutra',
                $daysUntil !== null => sprintf('Dospijeva za %d dana; odgoda do roka nema posljedicu', $daysUntil),
                default => 'Bez roka; odgoda ostaje u planu',
            };

            [$decision, $proposed, $reason] = $this->propose($remainingBam, $remainingBudget, $budget, $spend);
            if ($proposed !== null && $remainingBudget !== null) {
                $remainingBudget = Money::sub($remainingBudget, $proposed);
            }
            $balanceAfter = $availableToday !== null && $proposed !== null ? Money::sub($availableToday, $proposed) : null;
            if ($balanceAfter !== null) {
                $availableToday = $balanceAfter;
            }

            $items[] = [
                'plan_event_id' => $event->id,
                'partner' => $event->partner?->name,
                'partner_id' => $event->partner_id,
                'title' => $event->title,
                'due_on' => $due?->toDateString(),
                'expected_on' => $event->expected_on->toDateString(),
                'days_late' => $daysLate,
                'consequence' => $consequence,
                'remaining' => $remaining,
                'currency' => $event->currency,
                'remaining_bam' => $remainingBam,
                'proposed_decision' => $decision,
                'proposed_amount_bam' => $proposed,
                'balance_after_bam' => $balanceAfter,
                'reason' => $reason,
                'is_probable' => (bool) $event->is_probable,
                'source_type' => $event->source_type,
                'source_id' => $event->source_id,
            ];
        }

        return ['spend' => $spend, 'items' => $items, 'budget_bam' => $budget];
    }

    /**
     * Zapisuje odluku i mijenja plan događaj. Ništa se ne izvršava i ne šalje banci.
     */
    public function decide(PlanEvent $event, string $decision, int $userId, Carbon $today, ?string $amount = null, ?Carbon $newDate = null, ?string $reason = null): PaymentDecision
    {
        $today = $today->copy()->startOfDay();

        return DB::transaction(function () use ($event, $decision, $userId, $today, $amount, $newDate, $reason) {
            $record = PaymentDecision::create([
                'organization_id' => $event->organization_id,
                'invoice_id' => $event->source_type === \App\Models\Invoice::class ? $event->source_id : null,
                'plan_event_id' => $event->id,
                'decision_date' => $today->toDateString(),
                'decision' => $decision,
                'amount' => $amount,
                'new_expected_on' => $newDate?->toDateString(),
                'reason' => $reason,
                'decided_by' => $userId,
            ]);

            switch ($decision) {
                case 'pay':
                    $event->update(['expected_on' => $today->toDateString(), 'certainty' => 'confirmed', 'note' => $reason]);
                    break;
                case 'postpone':
                    $event->update(['expected_on' => ($newDate ?? $today->copy()->addDay())->toDateString(), 'note' => $reason]);
                    break;
                case 'hold':
                    $event->update(['expected_on' => $today->copy()->addDay()->toDateString(), 'note' => $reason ?? 'Zadržano za odluku']);
                    break;
                case 'partial':
                    $partial = Money::abs($amount ?? '0');
                    $total = Money::abs($event->amount);
                    if (Money::cmp($partial, '0') <= 0 || Money::cmp($partial, $total) >= 0) {
                        throw new \InvalidArgumentException('Djelimični iznos mora biti veći od nule i manji od preostalog');
                    }
                    PlanEvent::create([
                        'organization_id' => $event->organization_id,
                        'scenario_id' => $event->scenario_id,
                        'kind' => $event->kind,
                        'source_type' => $event->source_type,
                        'source_id' => $event->source_id,
                        'partner_id' => $event->partner_id,
                        'bank_account_id' => $event->bank_account_id,
                        'title' => $event->title.' (dio)',
                        'amount' => Money::neg($partial),
                        'currency' => $event->currency,
                        'due_on' => $event->due_on?->toDateString(),
                        'expected_on' => $today->toDateString(),
                        'certainty' => 'confirmed',
                        'is_probable' => $event->is_probable,
                        'status' => 'planned',
                        'days_overdue' => $event->days_overdue,
                        'owner_user_id' => $event->owner_user_id,
                        'note' => 'Djelimično plaćanje po odluci',
                        'created_by' => $userId,
                    ]);
                    $event->update([
                        'amount' => Money::neg(Money::sub($total, $partial)),
                        'expected_on' => ($newDate ?? $today->copy()->addDay())->toDateString(),
                        'note' => $reason,
                    ]);
                    break;
                default:
                    throw new \InvalidArgumentException('Nepoznata odluka: '.$decision);
            }

            return $record;
        });
    }

    /** @return array{0: string, 1: ?string, 2: string} */
    private function propose(?string $remainingBam, ?string $remainingBudget, ?string $budget, SpendTodayResult $spend): array
    {
        if ($remainingBam === null) {
            return ['hold', null, 'Nedostaje kurs za preračun u KM'];
        }
        if ($budget === null) {
            return ['hold', null, 'Nije moguće potvrditi raspoloživi novac: '.implode('; ', $spend->missingInputs)];
        }
        if (Money::cmp($remainingBam, $remainingBudget) <= 0) {
            return ['pay', $remainingBam, sprintf('Staje u današnju granicu (preostalo %s)', Money::format(Money::sub($remainingBudget, $remainingBam)))];
        }
        if (Money::cmp($remainingBudget, '0') > 0) {
            return ['partial', $remainingBudget, sprintf('Puni iznos premašuje granicu; moguće %s danas, ostatak poslije priliva', Money::format($remainingBudget))];
        }

        return ['postpone', null, 'Današnja granica je iskorišćena; plaćanje bi tražilo novi dug ili narušilo rezervu'];
    }
}
