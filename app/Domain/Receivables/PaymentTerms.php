<?php

namespace App\Domain\Receivables;

use App\Domain\Audit\Audit;
use App\Domain\Invoices\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Dogovoreni rok kupca. Prodaja je uglavnom avansna, pa je rok isti dan na fakturi tačan. Za kupce s dogovorenom odgodom
 * koristi se njihov rok, ali samo kad na dokumentu nije upisan stvarni (rok nedostaje ili je isti dan).
 */
class PaymentTerms
{
    public function __construct(private readonly Audit $audit) {}

    public static function dueDate(?Partner $partner, ?Carbon $issue, ?Carbon $due): ?Carbon
    {
        $days = (int) ($partner?->payment_terms_days ?? 0);
        if ($issue === null || $days <= 0 || ($due !== null && ! $due->isSameDay($issue))) {
            return $due;
        }

        return $issue->copy()->addDays($days);
    }

    /** Novi rok važi i za otvorene fakture iz ERP-a kojima je rok bio isti dan ili po starom dogovoru. */
    public function set(Partner $partner, ?int $days, User $by): void
    {
        $old = $partner->payment_terms_days === null ? null : (int) $partner->payment_terms_days;
        $days = $days ?: null;
        if ($old === $days) {
            return;
        }
        $open = Invoice::where('partner_id', $partner->id)->where('direction', 'receivable')->whereNotNull('erp_source_id')->whereNotNull('issue_date')
            ->whereNotIn('status', [...InvoiceStatus::CLOSED, InvoiceStatus::PAID, InvoiceStatus::RECONCILED])->get();
        $partner->forceFill(['payment_terms_days' => $days])->save();
        $this->audit->record('partner.payment_terms', $partner, ['payment_terms_days' => $old], ['payment_terms_days' => $days], null, $by->id);

        foreach ($open as $invoice) {
            $issue = $invoice->issue_date->copy();
            $byOldTerms = $invoice->due_date === null || $invoice->due_date->isSameDay($issue->copy()->addDays((int) $old));
            if (! $byOldTerms) {
                continue; // stvarni rok upisan na dokumentu
            }
            $new = self::dueDate($partner, $issue, $issue)->toDateString();
            if ($invoice->due_date?->toDateString() !== $new) {
                $before = $invoice->due_date?->toDateString();
                $invoice->forceFill(['due_date' => $new])->save();
                $this->audit->record('invoice.due_date', $invoice, ['due_date' => $before], ['due_date' => $new], 'Dogovoreni rok kupca', $by->id);
            }
        }
    }
}
