<?php

namespace App\Domain\Erp;

use App\Domain\Invoices\AllocationService;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\InvoiceStatus;
use App\Models\Allocation;
use App\Models\ErpDiscrepancy;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Čovjek potvrđuje storno fakture koja je u ERP-u obrisana ili stornirana. */
class CancelledInErp
{
    public function __construct(private readonly InvoiceService $invoices, private readonly AllocationService $allocations) {}

    public function applies(Invoice $invoice): bool
    {
        return ! in_array($invoice->status, InvoiceStatus::CLOSED, true) && $this->reports($invoice)->exists();
    }

    public function cancel(Invoice $invoice, User $by, string $reason): Invoice
    {
        if (! $this->applies($invoice)) {
            throw new InvoiceRuleViolation('Faktura je i dalje u PANTHEON-u, pa se ovdje ne stornira.');
        }

        return DB::transaction(function () use ($invoice, $by, $reason) {
            // Uplata i povrati se oslobađaju: uplata opet čeka povezivanje, odobrenje je opet neraspoređeno.
            $active = Allocation::where(fn ($q) => $q->where('invoice_id', $invoice->id)->orWhere('counter_invoice_id', $invoice->id))->whereNull('reverses_allocation_id')
                ->whereNotIn('id', Allocation::whereNotNull('reverses_allocation_id')->select('reverses_allocation_id'))->orderBy('id')->get();
            foreach ($active as $allocation) {
                $this->allocations->reverse($allocation, $by, 'faktura '.$invoice->number.' stornirana: '.$reason);
            }
            $result = $this->invoices->cancel($invoice->refresh(), $by, $reason);
            $this->reports($invoice)->update(['status' => 'resolved', 'resolved_by' => $by->id, 'resolution' => 'Stornirano u aplikaciji', 'updated_at' => now()]);

            return $result;
        });
    }

    private function reports(Invoice $invoice): Builder
    {
        return ErpDiscrepancy::query()->where('subject_type', Invoice::class)->where('subject_id', $invoice->id)->where('status', 'open')
            ->where(fn ($q) => $q->where('field', MissingInErp::FIELD)->orWhere(fn ($s) => $s->where('field', 'status')->where('erp_value', 'storno')));
    }
}
