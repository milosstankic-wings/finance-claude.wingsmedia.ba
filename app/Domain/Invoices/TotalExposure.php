<?php

namespace App\Domain\Invoices;

use App\Domain\Money\Money;
use App\Models\Invoice;
use App\Models\Organization;

/**
 * Ukupne obaveze bez dupliranja: predračun s konačnom = 0, avans primijenjen jednom.
 * Primjer iz codexa: predračun 10.000, avans 3.000, konačna 10.000, uplata 2.000 → 5.000 otvoreno, nikad 17.000 ili 20.000.
 */
final class TotalExposure
{
    /**
     * @return array<string, array<string, string>> po valuti: open_invoices, open_proformas_without_final, unused_advances, total_obligations
     */
    public static function payables(Organization $organization, string $direction = InvoiceType::DIRECTION_PAYABLE): array
    {
        $result = [];
        $invoices = Invoice::query()
            ->where('organization_id', $organization->id)
            ->where('direction', $direction)
            ->whereNotIn('status', InvoiceStatus::CLOSED)
            ->whereNotIn('type', [InvoiceType::CREDIT_NOTE])
            ->get();

        foreach ($invoices as $invoice) {
            $cur = $invoice->currency;
            $result[$cur] ??= ['open_invoices' => '0.0000', 'open_proformas_without_final' => '0.0000', 'unused_advances' => '0.0000', 'total_obligations' => '0.0000'];
            if (in_array($invoice->type, InvoiceType::OBLIGATION_TYPES, true)) {
                $result[$cur]['open_invoices'] = Money::add($result[$cur]['open_invoices'], OpenAmount::of($invoice));
            } else {
                // predračun ili avansna faktura
                if (! OpenAmount::hasFinal($invoice)) {
                    $result[$cur]['open_proformas_without_final'] = Money::add($result[$cur]['open_proformas_without_final'], OpenAmount::of($invoice));
                }
                $result[$cur]['unused_advances'] = Money::add($result[$cur]['unused_advances'], OpenAmount::unusedAdvance($invoice));
            }
        }
        foreach ($result as $cur => $r) {
            $result[$cur]['total_obligations'] = Money::add($r['open_invoices'], $r['open_proformas_without_final']);
        }

        return $result;
    }
}
