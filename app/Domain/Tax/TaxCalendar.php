<?php

namespace App\Domain\Tax;

use App\Domain\Audit\Audit;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Money\Money;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\PlanEvent;
use App\Models\TaxObligation;
use App\Models\TaxRule;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Poreski kalendar: PDV po mjesecu (izlazni − ulazni iz faktura u aplikaciji), akontacija poreza na dobit,
 * godišnji obračun. Aplikacija daje procjenu i iz čega je nastala; knjigovođa potvrđuje iznos iz prijave.
 * Stope i rokovi su pravila s datumom važenja. Nepoznato ostaje null i piše „nepoznato“.
 */
class TaxCalendar
{
    public const KINDS = ['vat' => 'PDV', 'import_vat' => 'Uvozni PDV', 'profit_advance' => 'Akontacija poreza na dobit', 'profit_annual' => 'Porez na dobit (godišnji)'];

    public function __construct(private readonly Audit $audit) {}

    /** Podrazumijevana pravila dok ih knjigovođa ne potvrdi: PDV 17 %, do 10. u mjesecu; akontacija do 10., iznos nepoznat. */
    public function ensureDefaultRules(Organization $organization): void
    {
        $defaults = [
            'vat' => ['valid_from' => '2006-01-01', 'rate' => '17', 'due_day' => 10, 'due_month_offset' => 1, 'period' => 'month', 'note' => 'Podrazumijevano; knjigovođa potvrđuje'],
            'profit_advance' => ['valid_from' => '2016-01-01', 'fixed_amount' => null, 'due_day' => 10, 'due_month_offset' => 1, 'period' => 'month', 'note' => 'Iznos akontacije unosi knjigovođa iz rješenja'],
            'profit_annual' => ['valid_from' => '2016-01-01', 'rate' => '10', 'due_day' => 31, 'due_month_offset' => 3, 'period' => 'year', 'note' => 'Godišnja prijava do 31. marta; iznos iz obračuna'],
        ];
        foreach ($defaults as $kind => $attrs) {
            if (! TaxRule::where('organization_id', $organization->id)->where('kind', $kind)->whereDate('valid_from', '<=', $attrs['valid_from'])->exists()) {
                TaxRule::create(['organization_id' => $organization->id, 'kind' => $kind] + $attrs);
            }
        }
    }

    public function ruleFor(Organization $organization, string $kind, Carbon $on): ?TaxRule
    {
        return TaxRule::where('organization_id', $organization->id)->where('kind', $kind)->whereDate('valid_from', '<=', $on->toDateString())->orderByDesc('valid_from')->first();
    }

    public function setRule(Organization $organization, string $kind, Carbon $validFrom, array $attrs, User $by, ?string $reason = null): TaxRule
    {
        if (! isset(self::KINDS[$kind])) {
            throw new InvoiceRuleViolation('Nepoznata vrsta poreza.');
        }
        $rule = TaxRule::updateOrCreate(
            ['organization_id' => $organization->id, 'kind' => $kind, 'valid_from' => $validFrom->toDateString()],
            array_merge(['due_day' => 10, 'due_month_offset' => 1, 'period' => $kind === 'profit_annual' ? 'year' : 'month'], $attrs, ['created_by' => $by->id])
        );
        $this->audit->record('tax.rule', $rule, null, $rule->only(['kind', 'valid_from', 'rate', 'fixed_amount', 'due_day', 'due_month_offset']), $reason, $by->id);

        return $rule;
    }

    /**
     * Osvježi procjene za mjesece od $monthsBack unazad do $monthsAhead unaprijed i poveži ih s planom.
     *
     * @return array{obligations: int, plan_created: int, plan_updated: int, unknown: int}
     */
    public function refresh(Organization $organization, Carbon $today, int $monthsBack = 12, int $monthsAhead = 3): array
    {
        $this->ensureDefaultRules($organization);
        $stats = ['obligations' => 0, 'plan_created' => 0, 'plan_updated' => 0, 'unknown' => 0];
        $start = $today->copy()->startOfMonth()->subMonths($monthsBack);
        for ($m = $start->copy(); $m->lte($today->copy()->startOfMonth()->addMonths($monthsAhead)); $m->addMonth()) {
            foreach (['vat', 'profit_advance'] as $kind) {
                $rule = $this->ruleFor($organization, $kind, $m);
                if (! $rule) {
                    continue;
                }
                $obligation = $this->upsertMonthly($organization, $kind, $rule, $m->copy(), $today);
                $stats['obligations']++;
                if ($obligation->amount() === null) {
                    $stats['unknown']++;
                }
            }
        }
        // Godišnji porez na dobit: za prethodnu godinu, iznos poznat tek iz obračuna.
        $year = Carbon::create($today->year - 1, 1, 1);
        if ($rule = $this->ruleFor($organization, 'profit_annual', $year)) {
            $this->upsertAnnual($organization, $rule, $year);
            $stats['obligations']++;
        }
        $sync = $this->syncPlan($organization, $today);
        $stats['plan_created'] = $sync['created'];
        $stats['plan_updated'] = $sync['updated'];

        return $stats;
    }

    private function upsertMonthly(Organization $organization, string $kind, TaxRule $rule, Carbon $month, Carbon $today): TaxObligation
    {
        $periodStart = $month->copy()->startOfMonth();
        $periodEnd = $month->copy()->endOfMonth();
        $due = $this->dueDate($periodEnd, $rule);
        $existing = TaxObligation::where('organization_id', $organization->id)->where('kind', $kind)->whereDate('period_start', $periodStart->toDateString())->first();
        if ($existing && in_array($existing->status, ['paid'], true)) {
            return $existing;
        }

        [$estimate, $basis] = $kind === 'vat' ? $this->estimateVat($organization, $periodStart, $periodEnd, $rule) : [$rule->fixed_amount, ['rule' => 'fixed_amount', 'rule_valid_from' => $rule->valid_from->toDateString()]];

        $attrs = ['period_end' => $periodEnd->toDateString(), 'due_on' => $due->toDateString(), 'estimated_amount' => $estimate, 'basis' => $basis];
        if ($existing) {
            $existing->fill($attrs);
            if ($existing->status === 'estimated' && $estimate !== null && Money::cmp($estimate, '0') < 0) {
                $existing->status = 'refund';
            } elseif ($existing->status === 'refund' && ($estimate === null || Money::cmp($estimate, '0') >= 0)) {
                $existing->status = 'estimated';
            }
            $existing->save();

            return $existing;
        }

        return TaxObligation::create($attrs + [
            'organization_id' => $organization->id, 'kind' => $kind, 'period_start' => $periodStart->toDateString(), 'currency' => 'BAM',
            'status' => $estimate !== null && Money::cmp($estimate, '0') < 0 ? 'refund' : 'estimated',
        ]);
    }

    private function upsertAnnual(Organization $organization, TaxRule $rule, Carbon $year): TaxObligation
    {
        $periodStart = $year->copy()->startOfYear();
        $periodEnd = $year->copy()->endOfYear();
        $due = $this->dueDate($periodEnd, $rule);

        return TaxObligation::where('organization_id', $organization->id)->where('kind', 'profit_annual')->whereDate('period_start', $periodStart->toDateString())->first()
            ?? TaxObligation::create(['organization_id' => $organization->id, 'kind' => 'profit_annual', 'period_start' => $periodStart->toDateString()] + ['period_end' => $periodEnd->toDateString(), 'due_on' => $due->toDateString(), 'currency' => 'BAM', 'estimated_amount' => null, 'basis' => ['note' => 'Iznos iz godišnjeg obračuna; akontacije se odbijaju'], 'status' => 'estimated']);
    }

    private function dueDate(Carbon $periodEnd, TaxRule $rule): Carbon
    {
        $due = $periodEnd->copy()->startOfMonth()->addMonths((int) $rule->due_month_offset);

        return $due->day(min((int) $rule->due_day, $due->daysInMonth));
    }

    /**
     * PDV = izlazni (potraživanja) − ulazni (obaveze) po datumu fakture u periodu, samo fakture koje nisu zatvorene ni vjerovatne.
     * Fakture bez PDV polja se broje i prijavljuju, ne pretpostavlja se stopa.
     *
     * @return array{0: ?string, 1: array<string, mixed>}
     */
    private function estimateVat(Organization $organization, Carbon $start, Carbon $end, TaxRule $rule): array
    {
        $invoices = Invoice::where('organization_id', $organization->id)->where('type', 'invoice')
            ->whereNotIn('status', InvoiceStatus::CLOSED)->where('is_probable', false)
            ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])->get();
        $output = '0';
        $input = '0';
        $missing = 0;
        $foreign = 0;
        foreach ($invoices as $i) {
            if ($i->tax_amount === null) {
                $missing++;

                continue;
            }
            $amount = (string) $i->tax_amount;
            if ($i->currency !== 'BAM') {
                if ($i->fx_rate === null) {
                    $foreign++;

                    continue;
                }
                $amount = Money::mul($amount, (string) $i->fx_rate);
            }
            if ($i->direction === 'receivable') {
                $output = Money::add($output, $amount);
            } else {
                $input = Money::add($input, $amount);
            }
        }
        $estimate = $invoices->isEmpty() ? null : Money::sub($output, $input);

        return [$estimate, [
            'rate' => $rule->rate, 'output_tax' => $output, 'input_tax' => $input, 'invoices' => $invoices->count(),
            'invoices_without_tax' => $missing, 'invoices_without_fx' => $foreign,
            'complete' => $missing === 0 && $foreign === 0,
        ]];
    }

    public function confirm(TaxObligation $obligation, ?string $amount, User $by, ?string $note = null): TaxObligation
    {
        $old = $obligation->only(['confirmed_amount', 'status']);
        $obligation->forceFill([
            'confirmed_amount' => $amount, 'confirmed_by' => $amount === null ? null : $by->id, 'confirmed_at' => $amount === null ? null : now(),
            'status' => $amount === null ? ($obligation->estimated_amount !== null && Money::cmp($obligation->estimated_amount, '0') < 0 ? 'refund' : 'estimated') : (Money::cmp($amount, '0') < 0 ? 'refund' : 'confirmed'),
            'note' => $note,
        ])->save();
        $this->audit->record('tax.confirmed', $obligation, $old, $obligation->only(['confirmed_amount', 'status']), $note, $by->id);

        return $obligation;
    }

    public function markPaid(TaxObligation $obligation, User $by, ?int $transactionId, ?string $note = null): TaxObligation
    {
        if ($obligation->amount() === null) {
            throw new InvoiceRuleViolation('Iznos nije poznat; prvo potvrdi iznos.');
        }
        $old = $obligation->only(['status']);
        $obligation->forceFill(['status' => 'paid', 'paid_transaction_id' => $transactionId, 'note' => $note ?? $obligation->note])->save();
        $this->audit->record('tax.paid', $obligation, $old, ['status' => 'paid'], $note, $by->id);
        PlanEvent::where('source_type', TaxObligation::class)->where('source_id', $obligation->id)->where('status', '!=', 'realized')->update(['status' => 'realized', 'days_overdue' => 0]);

        return $obligation;
    }

    /**
     * Plan: odliv na dan dospijeća za svaku poznatu, neplaćenu obavezu; povrat ulazi kao procijenjeni priliv.
     *
     * @return array{created: int, updated: int}
     */
    public function syncPlan(Organization $organization, Carbon $today): array
    {
        $stats = ['created' => 0, 'updated' => 0];
        $obligations = TaxObligation::where('organization_id', $organization->id)->where('status', '!=', 'paid')->where('due_on', '>=', $today->copy()->subMonths(6)->toDateString())->get();
        foreach ($obligations as $o) {
            $amount = $o->amount();
            $existing = PlanEvent::where('source_type', TaxObligation::class)->where('source_id', $o->id)->first();
            if ($amount === null || Money::cmp($amount, '0') === 0) {
                if ($existing && $existing->status !== 'realized') {
                    $existing->update(['status' => 'cancelled']);
                }

                continue;
            }
            if ($existing && $existing->status === 'realized') {
                continue;
            }
            $due = $o->due_on->copy()->startOfDay();
            $daysOverdue = $due->lt($today) ? (int) $due->diffInDays($today) : 0;
            $isRefund = Money::cmp($amount, '0') < 0;
            $attrs = [
                'kind' => 'tax', 'partner_id' => null, 'bank_account_id' => null,
                'title' => sprintf('%s %s', self::KINDS[$o->kind], $o->kind === 'profit_annual' ? $o->period_start->format('Y.') : $o->period_start->format('m/Y')),
                'amount' => $isRefund ? Money::abs($amount) : Money::neg($amount), 'currency' => 'BAM',
                'due_on' => $due->toDateString(), 'expected_on' => ($due->lt($today) ? $today : $due)->toDateString(),
                'certainty' => $o->confirmed_amount !== null ? 'confirmed' : 'estimated', 'is_probable' => false,
                'status' => $daysOverdue > 0 ? 'overdue' : 'planned', 'days_overdue' => $daysOverdue,
                'note' => $isRefund ? 'Očekivani povrat; priliv tek kad Uprava odobri' : ($o->confirmed_amount === null ? 'Procjena aplikacije; knjigovođa potvrđuje iz prijave' : null),
            ];
            if ($existing) {
                $existing->fill($attrs);
                if ($existing->isDirty()) {
                    $existing->save();
                    $stats['updated']++;
                }
            } else {
                PlanEvent::create($attrs + ['organization_id' => $organization->id, 'scenario_id' => null, 'source_type' => TaxObligation::class, 'source_id' => $o->id, 'created_by' => null]);
                $stats['created']++;
            }
        }

        return $stats;
    }

    /** @return Collection<int, TaxObligation> */
    public function upcoming(Organization $organization, Carbon $today): Collection
    {
        return TaxObligation::where('organization_id', $organization->id)->orderByDesc('period_start')->orderBy('kind')->get();
    }
}
