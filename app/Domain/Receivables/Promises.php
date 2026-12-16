<?php

namespace App\Domain\Receivables;

use App\Domain\Audit\Audit;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Money\Money;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\User;
use Illuminate\Support\Carbon;

/** Obećana uplata po fakturi i limit kupca; sve promjene u audit. */
class Promises
{
    public function __construct(private readonly Audit $audit) {}

    public function promise(Invoice $invoice, ?Carbon $on, ?string $note, User $by): Invoice
    {
        if ($invoice->direction !== 'receivable') {
            throw new InvoiceRuleViolation('Obećanje uplate vrijedi samo za potraživanja.');
        }
        $old = $invoice->only(['promised_on', 'promise_note']);
        $invoice->forceFill(['promised_on' => $on?->toDateString(), 'promise_note' => $note, 'promised_by' => $on ? $by->id : null])->save();
        $this->audit->record('receivable.promise', $invoice, $old, $invoice->only(['promised_on', 'promise_note']), $note, $by->id);

        return $invoice;
    }

    public function setLimit(Partner $partner, ?string $limit, ?string $kind, User $by, ?string $reason = null): Partner
    {
        if ($limit !== null && Money::cmp($limit, '0') < 0) {
            throw new InvoiceRuleViolation('Limit ne može biti negativan.');
        }
        $old = $partner->only(['credit_limit', 'customer_kind']);
        $partner->forceFill(['credit_limit' => $limit, 'customer_kind' => $kind])->save();
        $this->audit->record('partner.limit', $partner, $old, $partner->only(['credit_limit', 'customer_kind']), $reason, $by->id);

        return $partner;
    }
}
