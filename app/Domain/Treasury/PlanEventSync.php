<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use App\Models\Allocation;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\PlanEvent;
use Illuminate\Support\Carbon;

/**
 * Otvorene fakture → plan događaji. Ponovljivo: isti izvor (faktura) ima najviše jedan plan događaj.
 * Realizacija zamjenjuje plan; dospjelo neplaćeno ide u prvi dan s oznakom kašnjenja (codex 4.3).
 */
class PlanEventSync
{
    /** Statusi u kojima faktura ulazi u plan. Odobrena je potvrđena; provjerena ili na čekanju je vjerovatna obaveza. */
    public const OPEN_STATUSES = ['verified', 'awaiting_approval', 'approved', 'payment_planned', 'partially_paid'];

    public const CONFIRMED_STATUSES = ['approved', 'payment_planned', 'partially_paid'];

    public const CLOSED_STATUSES = ['paid', 'reconciled'];

    public const VOID_STATUSES = ['rejected', 'duplicate', 'cancelled'];

    /** Tipovi raspodjela koji smanjuju otvoreni iznos. Povrat (refund) ga ponovo otvara. */
    private const REDUCING_TYPES = ['payment', 'advance_applied', 'cash', 'credit_note', 'offset'];

    /** @return array{created: int, updated: int, realized: int, cancelled: int} */
    public function sync(Organization $organization, Carbon $today): array
    {
        $orders = app(\App\Domain\Purchasing\OrderPlanSync::class)->sync($organization, $today);
        $courier = app(\App\Domain\Courier\CourierPlanSync::class)->sync($organization, $today);
        $recurring = app(RecurringCosts::class)->sync($organization, $today);
        $payroll = app(PayrollFromStatements::class)->sync($organization, $today);
        $viaCourier = array_flip($courier['via_courier']);
        $today = $today->copy()->startOfDay();
        $stats = ['created' => 0, 'updated' => 0, 'realized' => 0, 'cancelled' => 0];

        $invoices = Invoice::query()
            ->where('organization_id', $organization->id)
            ->whereIn('status', array_merge(self::OPEN_STATUSES, self::CLOSED_STATUSES, self::VOID_STATUSES))
            ->get();

        foreach ($invoices as $invoice) {
            $existing = PlanEvent::query()
                ->where('source_type', Invoice::class)
                ->where('source_id', $invoice->id)
                ->first();

            if (in_array($invoice->status, self::VOID_STATUSES, true)) {
                if ($existing && $existing->status !== 'cancelled') {
                    $existing->update(['status' => 'cancelled']);
                    $stats['cancelled']++;
                }

                continue;
            }

            $open = $this->openAmount($invoice);
            $isClosed = in_array($invoice->status, self::CLOSED_STATUSES, true) || Money::cmp($open, '0') <= 0;

            if ($isClosed) {
                if ($existing && $existing->status !== 'realized') {
                    $existing->update(['status' => 'realized', 'days_overdue' => 0]);
                    $stats['realized']++;
                }

                continue;
            }

            if (isset($viaCourier[$invoice->id])) {
                // Kupac plaća kuriru: priliv je u planu kao otkup pošiljke, ne i kao faktura (codex 4: ne četiri priliva).
                if ($existing && ! in_array($existing->status, ['cancelled', 'realized'], true)) {
                    $existing->update(['status' => 'cancelled', 'note' => 'U planu kao otkup preko kurira']);
                    $stats['cancelled']++;
                }

                continue;
            }

            if ($existing && $existing->status === 'realized' && $existing->realized_transaction_id !== null) {
                // Ručno ili bankom označeno kao realizovano: ne vraćamo u plan.
                continue;
            }

            $attributes = $this->attributesFor($invoice, $open, $today);

            if ($existing) {
                $existing->fill($attributes);
                if ($existing->isDirty()) {
                    $existing->save();
                    $stats['updated']++;
                }
            } else {
                PlanEvent::create($attributes + [
                    'organization_id' => $organization->id,
                    'scenario_id' => null,
                    'source_type' => Invoice::class,
                    'source_id' => $invoice->id,
                    'created_by' => null,
                ]);
                $stats['created']++;
            }
        }

        $stats['orders'] = $orders;
        $stats['courier'] = $courier;
        $stats['recurring'] = $recurring;
        $stats['payroll'] = $payroll;

        return $stats;
    }

    /**
     * Otvoreni iznos fakture u njenoj valuti: bruto − raspodjele koje smanjuju + storna + povrati.
     * Privremena verzija za plan; grana Invoices daje mjerodavnu.
     */
    public function openAmount(Invoice $invoice): string
    {
        if ($invoice->type === 'credit_note') {
            return '0.0000'; // odobrenje nije novčani tok
        }
        $allocations = Allocation::query()->where('invoice_id', $invoice->id)->get();
        $reduced = '0';
        foreach ($allocations as $allocation) {
            $amount = (string) $allocation->amount;
            $reduces = in_array($allocation->type, self::REDUCING_TYPES, true);
            if ($allocation->reverses_allocation_id !== null) {
                // Storno raspodjele vraća efekat originala.
                $reduces = ! $reduces;
            }
            $reduced = $reduces ? Money::add($reduced, $amount) : Money::sub($reduced, $amount);
        }

        return Money::sub($invoice->gross_amount, $reduced);
    }

    private function attributesFor(Invoice $invoice, string $open, Carbon $today): array
    {
        $isPayable = $invoice->direction === 'payable';
        $due = $invoice->due_date ? Carbon::parse($invoice->due_date)->startOfDay() : null;
        $daysOverdue = $due && $due->lt($today) ? (int) $due->diffInDays($today) : 0;
        $expected = $due === null || $due->lt($today) ? $today->copy() : $due->copy();
        $confirmed = in_array($invoice->status, self::CONFIRMED_STATUSES, true);
        $probable = $isPayable && ! $confirmed;

        return [
            'kind' => $isPayable ? 'payable' : 'receivable',
            'partner_id' => $invoice->partner_id,
            'bank_account_id' => null,
            'title' => sprintf('%s %s', $isPayable ? 'Faktura' : 'Potraživanje', $invoice->number),
            'amount' => $isPayable ? Money::neg($open) : $open,
            'currency' => $invoice->currency,
            'due_on' => $due?->toDateString(),
            'expected_on' => $expected->toDateString(),
            'certainty' => $isPayable ? ($confirmed ? 'confirmed' : 'expected') : 'expected',
            'is_probable' => $probable,
            'status' => $daysOverdue > 0 ? 'overdue' : 'planned',
            'days_overdue' => $daysOverdue,
            'note' => $due === null ? 'Bez datuma dospijeća: planirano za danas' : null,
        ];
    }
}
