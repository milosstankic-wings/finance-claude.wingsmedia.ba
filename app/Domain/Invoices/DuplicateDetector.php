<?php

namespace App\Domain\Invoices;

use App\Domain\Money\Money;
use App\Models\Invoice;
use Illuminate\Support\Carbon;

/**
 * Duplikati (codex 4.1.6): isti dobavljač + normalizovan broj + poslovna godina + tip = blokirajući duplikat (fotografija i PDF
 * iste fakture). Sličnost iznosa, datuma, valute ili narudžbe = mogući duplikat za pregled. Nikad automatsko spajanje samo po iznosu.
 */
class DuplicateDetector
{
    public const BLOCKING = 'blocking';
    public const POSSIBLE = 'possible';

    /**
     * @param  array<string, mixed>|Invoice  $candidate  organization_id, partner_id, number, type, issue_date?, gross_amount?, currency?, order_reference?
     * @return DuplicateCheckResult
     */
    public function check(array|Invoice $candidate): DuplicateCheckResult
    {
        $c = $candidate instanceof Invoice ? $candidate->toArray() : $candidate;
        $selfId = $candidate instanceof Invoice ? $candidate->id : ($c['id'] ?? null);
        $issueDate = ! empty($c['issue_date']) ? Carbon::parse($c['issue_date']) : null;
        $normalized = $c['normalized_number'] ?? InvoiceNumber::normalize($c['number'] ?? '');
        $fiscalYear = $c['fiscal_year'] ?? InvoiceNumber::fiscalYear($issueDate);
        $type = $c['type'] ?? InvoiceType::INVOICE;

        $base = Invoice::query()
            ->where('organization_id', $c['organization_id'])
            ->where('partner_id', $c['partner_id'])
            ->whereNotIn('status', [InvoiceStatus::DUPLICATE, InvoiceStatus::CANCELLED, InvoiceStatus::REJECTED]);
        if ($selfId) {
            $base->whereKeyNot($selfId);
        }

        $result = new DuplicateCheckResult;

        if ($normalized !== '') {
            foreach ((clone $base)->where('normalized_number', $normalized)->where('fiscal_year', $fiscalYear)->where('type', $type)->get() as $match) {
                $result->add($match, self::BLOCKING, 'Isti dobavljač, broj, poslovna godina i tip dokumenta.');
            }
        }

        $gross = isset($c['gross_amount']) ? Money::parse((string) $c['gross_amount']) : null;
        if ($gross !== null && Money::cmp($gross, '0') !== 0) {
            $tol = Money::abs(Money::mul($gross, Money::div((string) config('invoices.duplicate_amount_tolerance_pct', '0.5'), '100')));
            $window = (int) config('invoices.duplicate_date_window_days', 7);
            $query = (clone $base)
                ->whereBetween('gross_amount', [Money::sub($gross, $tol), Money::add($gross, $tol)]);
            if ($issueDate) {
                $query->where(function ($q) use ($issueDate, $window, $c) {
                    $q->whereBetween('issue_date', [$issueDate->copy()->subDays($window)->toDateString(), $issueDate->copy()->addDays($window)->toDateString()]);
                    if (! empty($c['order_reference'])) {
                        $q->orWhere('order_reference', $c['order_reference']);
                    }
                });
            }
            foreach ($query->get() as $match) {
                if ($result->has($match->id)) {
                    continue;
                }
                $reasons = ['Isti dobavljač i iznos u toleranciji'];
                if (! empty($c['currency']) && $match->currency === $c['currency']) {
                    $reasons[] = 'ista valuta';
                }
                if ($issueDate && $match->issue_date && abs($issueDate->diffInDays($match->issue_date, false)) <= $window) {
                    $reasons[] = 'datum u prozoru od '.$window.' dana';
                }
                if (! empty($c['order_reference']) && $match->order_reference === $c['order_reference']) {
                    $reasons[] = 'ista narudžba';
                }
                $result->add($match, self::POSSIBLE, implode(', ', $reasons).'. Potreban pregled, ne spaja se automatski.');
            }
        }

        return $result;
    }
}
