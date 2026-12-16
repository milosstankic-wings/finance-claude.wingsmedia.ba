<?php

namespace App\Domain\Receivables;

use App\Domain\Access\Scope;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Money\Money;
use App\Models\Invoice;
use App\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Starosna struktura potraživanja (codex 4.4): nedospjelo, 1–15, 16–30, 31–60, 61–90, preko 90 dana,
 * po kupcu, s limitom, odgovornom osobom, obećanom uplatom i istorijom kašnjenja. Iznosi u valuti fakture,
 * zbir po valuti; nema preračuna starih faktura današnjim kursom.
 */
class Aging
{
    public const BUCKETS = ['current' => 'Nedospjelo', 'd1_15' => '1–15', 'd16_30' => '16–30', 'd31_60' => '31–60', 'd61_90' => '61–90', 'd90p' => 'preko 90'];

    public static function bucket(?Carbon $dueDate, Carbon $today): string
    {
        if ($dueDate === null || $dueDate->gte($today)) {
            return 'current';
        }
        $days = (int) $dueDate->diffInDays($today);

        return match (true) {
            $days <= 15 => 'd1_15',
            $days <= 30 => 'd16_30',
            $days <= 60 => 'd31_60',
            $days <= 90 => 'd61_90',
            default => 'd90p',
        };
    }

    /**
     * @return array{customers: Collection<int, array<string, mixed>>, totals: array<string, array<string, string>>, invoices: Collection<int, Invoice>}
     */
    public function build(Organization $organization, Scope $scope, Carbon $today, ?string $currency = null): array
    {
        $query = Invoice::query()->with(['partner.owner', 'promisedBy'])
            ->where('organization_id', $organization->id)->where('direction', 'receivable')
            ->whereNotIn('status', array_merge(InvoiceStatus::CLOSED, [InvoiceStatus::PAID, InvoiceStatus::RECONCILED]))
            ->when($currency, fn ($q) => $q->where('currency', $currency))
            ->orderBy('due_date');
        $scope->applyToInvoices($query);

        $invoices = $query->get()->each(function (Invoice $i) use ($today) {
            $i->open_amount = OpenAmount::of($i);
            $i->aging_bucket = self::bucket($i->due_date, $today);
            $i->days_overdue = $i->due_date && $i->due_date->lt($today) ? (int) $i->due_date->diffInDays($today) : 0;
        })->filter(fn (Invoice $i) => Money::cmp($i->open_amount, '0') > 0)->values();

        $customers = $invoices->groupBy('partner_id')->map(function (Collection $group) use ($today) {
            $partner = $group->first()->partner;
            $byCurrency = [];
            foreach ($group as $i) {
                $c = $i->currency;
                $byCurrency[$c] ??= array_fill_keys(array_keys(self::BUCKETS), '0.0000') + ['total' => '0.0000'];
                $byCurrency[$c][$i->aging_bucket] = Money::add($byCurrency[$c][$i->aging_bucket], $i->open_amount);
                $byCurrency[$c]['total'] = Money::add($byCurrency[$c]['total'], $i->open_amount);
            }
            $maxDays = (int) $group->max('days_overdue');
            $promised = $group->filter(fn ($i) => $i->promised_on)->sortBy('promised_on');
            $limit = $partner?->credit_limit;
            $mainCurrency = $partner?->default_currency ?? array_key_first($byCurrency);
            $exposure = $byCurrency[$mainCurrency]['total'] ?? null;

            return [
                'partner' => $partner,
                'owner' => $partner?->owner,
                'kind' => $partner?->customer_kind,
                'by_currency' => $byCurrency,
                'invoices' => $group->count(),
                'max_days_overdue' => $maxDays,
                'oldest_due' => $group->whereNotNull('due_date')->min('due_date'),
                'promised_on' => $promised->first()?->promised_on,
                'promises_broken' => $group->filter(fn ($i) => $i->promised_on && $i->promised_on->lt($today))->count(),
                'limit' => $limit,
                'limit_currency' => $mainCurrency,
                'over_limit' => $limit !== null && $exposure !== null && Money::cmp($exposure, $limit) > 0,
                'history' => $this->history($partner?->id, $today),
            ];
        })->sortByDesc(fn ($c) => $c['max_days_overdue'])->values();

        $totals = [];
        foreach ($invoices as $i) {
            $c = $i->currency;
            $totals[$c] ??= array_fill_keys(array_keys(self::BUCKETS), '0.0000') + ['total' => '0.0000'];
            $totals[$c][$i->aging_bucket] = Money::add($totals[$c][$i->aging_bucket], $i->open_amount);
            $totals[$c]['total'] = Money::add($totals[$c]['total'], $i->open_amount);
        }

        return ['customers' => $customers, 'totals' => $totals, 'invoices' => $invoices];
    }

    /** Istorija kašnjenja: prosječno i najveće kašnjenje plaćenih faktura u posljednjih 12 mjeseci (po datumu plaćanja iz raspodjela). */
    public function history(?int $partnerId, Carbon $today): array
    {
        if ($partnerId === null) {
            return ['paid' => 0, 'avg_days_late' => null, 'max_days_late' => null];
        }
        $paid = Invoice::query()->with('allocations')->where('partner_id', $partnerId)->where('direction', 'receivable')
            ->whereIn('status', [InvoiceStatus::PAID, InvoiceStatus::RECONCILED])->whereNotNull('due_date')
            ->where('issue_date', '>=', $today->copy()->subMonths(12)->toDateString())->get();
        $delays = [];
        foreach ($paid as $i) {
            $last = $i->allocations->where('type', 'payment')->max('created_at');
            if ($last) {
                $delays[] = max(0, (int) $i->due_date->diffInDays(Carbon::parse($last), false));
            }
        }

        return ['paid' => count($delays), 'avg_days_late' => $delays ? (int) round(array_sum($delays) / count($delays)) : null, 'max_days_late' => $delays ? max($delays) : null];
    }
}
