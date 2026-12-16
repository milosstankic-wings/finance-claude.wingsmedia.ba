<?php

namespace App\Domain\Treasury;

use App\Domain\Audit\Audit;
use App\Domain\Invoices\InvoiceType;
use App\Domain\Money\Money;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\PaymentDecision;
use App\Models\PlanEvent;
use App\Models\RecurringCost;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Plate i fiksni troškovi: jednom uneseni, sami prave odlive u planu za narednih 18 mjeseci.
 * Iznos se mijenja novom verzijom s datumom važenja. Nepoznat iznos ne ulazi u plan i prijavljuje se.
 * Jedno dospijeće = jedan plan događaj (ključ: trošak + due_on); ručna odluka o datumu ili djelimičnom plaćanju se poštuje.
 */
class RecurringCosts
{
    public const HORIZON_MONTHS = 18;

    /** Vrste su ujedno vrste plan događaja; porezi se vode na ekranu Porezi. */
    public const KINDS = [
        'payroll' => 'Plate i doprinosi', 'rent' => 'Najam', 'loan_principal' => 'Rata kredita ili lizinga', 'utilities' => 'Struja, voda, grijanje',
        'telecom' => 'Telefon i internet', 'subscription' => 'Programi i pretplate', 'services' => 'Knjigovođa i druge usluge', 'insurance' => 'Osiguranje',
        'marketing' => 'Oglasi', 'transport' => 'Prevoz i vozila', 'owner' => 'Isplata vlasniku', 'other' => 'Ostalo',
    ];

    public const INTERVALS = [1 => 'svaki mjesec', 3 => 'svaka 3 mjeseca', 6 => 'svakih 6 mjeseci', 12 => 'jednom godišnje'];

    public const CURRENCIES = ['BAM', 'EUR', 'USD'];

    public function __construct(private readonly Audit $audit, private readonly FxConverter $fx) {}

    /** @param array{kind:string,name:string,currency:string,interval_months:int,first_due_on:string,amount:?string,partner_id?:?int,is_estimate?:bool,arrives_as_invoice?:bool,note?:?string} $data */
    public function create(Organization $organization, array $data, ?User $by): RecurringCost
    {
        return DB::transaction(function () use ($organization, $data, $by) {
            $amount = $data['amount'];
            unset($data['amount']);
            $cost = RecurringCost::create($data + ['organization_id' => $organization->id, 'created_by' => $by?->id]);
            $cost->amounts()->create(['valid_from' => $cost->first_due_on->toDateString(), 'amount' => $amount, 'created_by' => $by?->id]);
            // Iznos plate se ne upisuje u evidenciju promjena: nju čitaju i korisnici bez prava na plate.
            $this->audit->record('recurring_cost.created', $cost, null, ['kind' => $cost->kind, 'interval_months' => $cost->interval_months], null, $by?->id);

            return $cost;
        });
    }

    public function changeAmount(RecurringCost $cost, ?string $amount, Carbon $validFrom, User $by, ?string $reason = null): void
    {
        $cost->amounts()->create(['valid_from' => $validFrom->toDateString(), 'amount' => $amount, 'reason' => $reason, 'created_by' => $by->id]);
        $cost->unsetRelation('amounts');
        $this->audit->record('recurring_cost.amount_changed', $cost, null, ['valid_from' => $validFrom->toDateString()], $reason, $by->id);
    }

    /** Posljednji dan važenja; dospijeća poslije njega nestaju iz plana, ranija neplaćena ostaju. */
    public function end(RecurringCost $cost, Carbon $endsOn, User $by, ?string $reason = null): void
    {
        $old = ['ends_on' => $cost->ends_on?->toDateString()];
        $cost->update(['ends_on' => $endsOn->toDateString()]);
        $this->audit->record('recurring_cost.ended', $cost, $old, ['ends_on' => $endsOn->toDateString()], $reason, $by->id);
    }

    /** Dospijeće je plaćeno. Transakcija je neobavezna (plate obično idu u više naloga) i smije zatvoriti samo jedno dospijeće. */
    public function markPaid(PlanEvent $event, User $by, ?Transaction $transaction = null): void
    {
        if ($transaction !== null && ! $this->candidates($event)->contains('id', $transaction->id)) {
            throw new \InvalidArgumentException('Ta transakcija ne odgovara dospijeću ili je već iskorištena.');
        }
        DB::transaction(function () use ($event, $by, $transaction) {
            $this->occurrence($event)->get()->each(fn ($e) => $e->update(['status' => 'realized', 'days_overdue' => 0, 'realized_transaction_id' => $transaction?->id]));
            $transaction?->forceFill(['match_status' => 'matched'])->save();
            $this->audit->record('recurring_cost.paid', $event, ['status' => $event->status], ['status' => 'realized', 'transaction_id' => $transaction?->id], null, $by->id);
        });
    }

    public function undoPaid(PlanEvent $event, User $by): void
    {
        DB::transaction(function () use ($event, $by) {
            $event->realizedTransaction?->forceFill(['match_status' => 'unmatched'])->save();
            $this->occurrence($event)->get()->each(fn ($e) => $e->update(['status' => 'planned', 'realized_transaction_id' => null]));
            $this->audit->record('recurring_cost.paid_undone', $event, ['status' => 'realized'], ['status' => 'planned'], null, $by->id);
        });
    }

    /**
     * Odlivi s izvoda koji tačno odgovaraju dospijeću: isti iznos i valuta, od 10 dana prije do 20 dana poslije, još neuparene.
     *
     * @return Collection<int, Transaction>
     */
    public function candidates(PlanEvent $event): Collection
    {
        return Transaction::where('organization_id', $event->organization_id)->where('currency', $event->currency)->where('amount', $event->amount)
            ->whereIn('match_status', ['unmatched', 'suggested'])->whereNotIn('kind', ['internal_transfer', 'fx_conversion', 'fx_revaluation'])
            ->whereDate('booked_on', '>=', $event->due_on->copy()->subDays(10)->toDateString())->whereDate('booked_on', '<=', $event->due_on->copy()->addDays(20)->toDateString())
            ->orderBy('booked_on')->get();
    }

    /** @return array{created: int, updated: int, cancelled: int} */
    public function sync(Organization $organization, Carbon $today): array
    {
        // Dva istovremena otvaranja plana ne smiju napraviti dvije plate.
        return Cache::lock('recurring-costs-sync-'.$organization->id, 30)->block(10, fn () => DB::transaction(fn () => $this->syncUnlocked($organization, $today->copy()->startOfDay())));
    }

    private function syncUnlocked(Organization $organization, Carbon $today): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'cancelled' => 0];
        foreach (RecurringCost::with('amounts')->where('organization_id', $organization->id)->get() as $cost) {
            $events = PlanEvent::where('source_type', RecurringCost::class)->where('source_id', $cost->id)->orderBy('id')->get()->groupBy(fn ($e) => $e->due_on->toDateString());
            $decisions = PaymentDecision::whereIn('plan_event_id', $events->flatten()->pluck('id'))->get()->groupBy('plan_event_id');
            $invoices = $this->coveringInvoices($cost);
            $wanted = [];
            foreach ($this->dueDates($cost, $today->copy()->addMonthsNoOverflow(self::HORIZON_MONTHS)) as $due) {
                $key = $due->toDateString();
                $amount = $cost->amountOn($due);
                if ($amount === null || Money::isZero($amount)) {
                    continue; // nepoznato se prijavljuje, ne planira kao nula
                }
                $wanted[$key] = true;
                $existing = $events->get($key, collect());
                if ($existing->contains('status', 'realized')) {
                    continue;
                }
                if ($invoice = $invoices->get($due->format('Y-m'))) {
                    foreach ($existing as $e) {
                        $stats['cancelled'] += $e->status === 'cancelled' ? 0 : 1;
                        $e->update(['status' => 'cancelled', 'note' => 'Stigla faktura '.$invoice->number.'; u planu je faktura']);
                    }

                    continue;
                }
                $late = $due->lt($today) ? (int) $due->diffInDays($today) : 0;
                $attrs = [
                    'kind' => $cost->kind, 'partner_id' => $cost->partner_id, 'title' => $cost->name, 'currency' => $cost->currency,
                    'certainty' => $cost->is_estimate ? 'estimated' : 'confirmed', 'status' => $late > 0 ? 'overdue' : 'planned', 'days_overdue' => $late,
                ];
                if ($existing->isEmpty()) {
                    PlanEvent::create($attrs + [
                        'organization_id' => $organization->id, 'scenario_id' => null, 'source_type' => RecurringCost::class, 'source_id' => $cost->id, 'is_probable' => false,
                        'amount' => Money::neg($amount), 'due_on' => $key, 'expected_on' => ($late > 0 ? $today : $due)->toDateString(), 'note' => null, 'created_by' => null,
                    ]);
                    $stats['created']++;

                    continue;
                }
                $split = $existing->count() > 1;
                foreach ($existing as $e) {
                    $decided = $decisions->has($e->id) || $split;
                    $fill = $split ? array_diff_key($attrs, ['title' => 1]) : $attrs + ['amount' => Money::neg($amount)];
                    $expected = $decided ? max($e->expected_on->toDateString(), $today->toDateString()) : ($late > 0 ? $today : $due)->toDateString();
                    $fill += ['expected_on' => $expected] + ($e->status === 'cancelled' ? ['note' => null] : []);
                    $e->fill($fill);
                    if ($e->isDirty()) {
                        $e->save();
                        $stats['updated']++;
                    }
                }
            }
            foreach ($events as $key => $group) {
                foreach (isset($wanted[$key]) ? [] : $group as $e) {
                    if (! in_array($e->status, ['realized', 'cancelled'], true)) {
                        $e->update(['status' => 'cancelled', 'note' => 'Trošak više ne važi za ovaj datum']);
                        $stats['cancelled']++;
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * Pregled za ekran: mjesečni teret u KM po vrsti. Tromjesečni i godišnji troškovi su svedeni na mjesec.
     * Nepoznat iznos i nedostajući kurs se broje odvojeno, nikad kao nula.
     *
     * @param  Collection<int, RecurringCost>  $costs
     * @return array{by_kind: array<string, string>, total: string, unknown: int, missing_fx: int}
     */
    public function monthly(Collection $costs, Carbon $today): array
    {
        $out = ['by_kind' => [], 'total' => '0', 'unknown' => 0, 'missing_fx' => 0];
        foreach ($costs->filter(fn ($c) => $c->isActiveOn($today)) as $cost) {
            $amount = $this->currentAmount($cost, $today);
            if ($amount === null) {
                $out['unknown']++;

                continue;
            }
            $bam = $this->fx->toBam($amount, $cost->currency, $today);
            if ($bam === null) {
                $out['missing_fx']++;

                continue;
            }
            $month = Money::round(Money::div($bam, (string) $cost->interval_months), 4);
            $out['by_kind'][$cost->kind] = Money::add($out['by_kind'][$cost->kind] ?? '0', $month);
            $out['total'] = Money::add($out['total'], $month);
        }
        uasort($out['by_kind'], fn ($a, $b) => Money::cmp($b, $a));

        return $out;
    }

    /** Iznos danas, a za trošak koji tek počinje iznos od prvog dospijeća. */
    public function currentAmount(RecurringCost $cost, Carbon $today): ?string
    {
        return $cost->amountOn($cost->first_due_on->gt($today) ? $cost->first_due_on : $today);
    }

    /** Aktivni troškovi bez iznosa: plan ih ne vidi, pa „koliko smijem danas“ nije potvrđeno. */
    public function unknownCount(Organization $organization, Carbon $today): int
    {
        return RecurringCost::with('amounts')->where('organization_id', $organization->id)->get()
            ->filter(fn ($c) => $c->isActiveOn($today) && $this->currentAmount($c, $today) === null)->count();
    }

    public function hasPayroll(Organization $organization, Carbon $today): bool
    {
        return PlanEvent::where('organization_id', $organization->id)->where('kind', 'payroll')->whereIn('status', ['planned', 'overdue'])->exists()
            || RecurringCost::where('organization_id', $organization->id)->where('kind', 'payroll')->get()->contains(fn ($c) => $c->isActiveOn($today));
    }

    /** @return list<Carbon> dan u mjesecu iz prvog dospijeća; u kraćem mjesecu posljednji dan */
    private function dueDates(RecurringCost $cost, Carbon $until): array
    {
        $first = $cost->first_due_on->copy()->startOfDay();
        $last = $cost->ends_on && $cost->ends_on->lt($until) ? $cost->ends_on : $until;
        $dates = [];
        for ($i = 0; ($due = $first->copy()->addMonthsNoOverflow($i * $cost->interval_months))->toDateString() <= $last->toDateString(); $i++) {
            $dates[] = $due;
        }

        return $dates;
    }

    /** @return Collection<string, Invoice> po mjesecu dospijeća; samo fakture koje su i same u planu ili zatvorene */
    private function coveringInvoices(RecurringCost $cost): Collection
    {
        if (! $cost->arrives_as_invoice || $cost->partner_id === null) {
            return collect();
        }

        return Invoice::where('organization_id', $cost->organization_id)->where('partner_id', $cost->partner_id)->where('direction', InvoiceType::DIRECTION_PAYABLE)
            ->whereIn('type', InvoiceType::OBLIGATION_TYPES)->whereIn('status', [...PlanEventSync::OPEN_STATUSES, ...PlanEventSync::CLOSED_STATUSES])
            ->whereNotNull('due_date')->get()->keyBy(fn ($i) => $i->due_date->format('Y-m'));
    }

    private function occurrence(PlanEvent $event)
    {
        return PlanEvent::where('source_type', RecurringCost::class)->where('source_id', $event->source_id)->whereDate('due_on', $event->due_on->toDateString())->where('status', '!=', 'cancelled');
    }
}
