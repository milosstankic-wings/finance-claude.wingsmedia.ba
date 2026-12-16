<?php

namespace App\Domain\Invoices;

use App\Domain\Money\Money;
use App\Models\Allocation;
use App\Models\Invoice;

/**
 * Otvoreni iznos fakture iz raspodjela. Poništene raspodjele imaju negativan iznos i isti tip, pa se zbirovi sami ispravljaju.
 * Knjižno odobrenje nije dug ni očekivani priliv (open 0): umanjuje fakturu tek kad se na nju rasporedi.
 * Predračun na koji se veže konačna faktura nije obaveza (open 0). Avans/predračun bez konačne: otvoreno = ukupno − plaćeno.
 */
final class OpenAmount
{
    public const REDUCING_TYPES = [
        Allocation::TYPE_PAYMENT, Allocation::TYPE_ADVANCE_APPLIED, Allocation::TYPE_CREDIT_NOTE, Allocation::TYPE_OFFSET, Allocation::TYPE_CASH,
    ];

    public static function of(Invoice $invoice): string
    {
        if ($invoice->type === InvoiceType::CREDIT_NOTE || in_array($invoice->status, InvoiceStatus::CLOSED, true)) {
            return '0.0000';
        }
        if (in_array($invoice->type, InvoiceType::ADVANCE_SOURCE_TYPES, true) && self::hasFinal($invoice)) {
            return '0.0000';
        }
        $totals = self::totals($invoice);
        $reduced = Money::add($totals[Allocation::TYPE_PAYMENT], $totals[Allocation::TYPE_ADVANCE_APPLIED], $totals[Allocation::TYPE_CREDIT_NOTE], $totals[Allocation::TYPE_OFFSET], $totals[Allocation::TYPE_CASH]);

        return Money::add(Money::sub($invoice->gross_amount, $reduced), $totals[Allocation::TYPE_REFUND]);
    }

    /** Koliko je stvarno plaćeno (uplate + gotovina − povrati), bez avansa i kompenzacija. */
    public static function paid(Invoice $invoice): string
    {
        $t = self::totals($invoice);

        return Money::sub(Money::add($t[Allocation::TYPE_PAYMENT], $t[Allocation::TYPE_CASH]), $t[Allocation::TYPE_REFUND]);
    }

    /** Neiskorišćeni avans: plaćeno na avans/predračun − već primijenjeno na konačne fakture. */
    public static function unusedAdvance(Invoice $advance): string
    {
        if (! in_array($advance->type, InvoiceType::ADVANCE_SOURCE_TYPES, true)) {
            return '0.0000';
        }
        $applied = Allocation::query()
            ->where('counter_invoice_id', $advance->id)
            ->where('type', Allocation::TYPE_ADVANCE_APPLIED)
            ->get()
            ->reduce(fn ($carry, Allocation $a) => Money::add($carry, $a->amount), '0');

        $unused = Money::sub(self::paid($advance), $applied);

        return Money::cmp($unused, '0') < 0 ? '0.0000' : $unused;
    }

    /** Neraspoređeni dio knjižnog odobrenja. */
    public static function unusedCredit(Invoice $creditNote): string
    {
        $used = Allocation::query()->where('counter_invoice_id', $creditNote->id)->where('type', Allocation::TYPE_CREDIT_NOTE)->get()
            ->reduce(fn ($c, Allocation $a) => Money::add($c, $a->amount), '0');

        return Money::sub($creditNote->gross_amount, $used);
    }

    public static function hasFinal(Invoice $invoice): bool
    {
        return Invoice::query()
            ->where('related_invoice_id', $invoice->id)
            ->whereIn('type', InvoiceType::OBLIGATION_TYPES)
            ->whereNotIn('status', InvoiceStatus::CLOSED)
            ->exists();
    }

    /** @return array<string, string> zbir po tipu raspodjele, poništene uključene (negativne) */
    public static function totals(Invoice $invoice): array
    {
        $totals = array_fill_keys(Allocation::TYPES, '0.0000');
        foreach (Allocation::query()->where('invoice_id', $invoice->id)->get() as $allocation) {
            $totals[$allocation->type] = Money::add($totals[$allocation->type] ?? '0', $allocation->amount);
        }

        return $totals;
    }
}
