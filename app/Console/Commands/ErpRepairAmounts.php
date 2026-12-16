<?php

namespace App\Console\Commands;

use App\Domain\Audit\Audit;
use App\Domain\Money\Money;
use App\Models\Allocation;
use App\Models\ErpRecord;
use App\Models\Invoice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Prvi uvoz 17.12.2026. je „468.5000“ pročitao kao 4.685.000. Izvorni ERP zapis je sačuvan, pa se iznos računa ponovo iz njega.
 * Dira samo fakture čiji je iznos tačno 10.000 puta veći od izvornog i povrate raspoređene među njima.
 */
class ErpRepairAmounts extends Command
{
    private const FACTOR = '10000';

    protected $signature = 'erp:repair-amounts {--apply : Upiši ispravke; bez ovoga samo prikazuje}';

    protected $description = 'Ispravi iznose ERP faktura koji su pri uvozu pomnoženi sa 10.000';

    public function handle(Audit $audit): int
    {
        $fixes = [];
        ErpRecord::whereIn('entity', ['invoice_in', 'invoice_out'])->where('mapped_type', Invoice::class)->whereNotNull('mapped_id')->orderBy('id')
            ->each(function (ErpRecord $record) use (&$fixes) {
                $invoice = isset($fixes[$record->mapped_id]) ? null : Invoice::find($record->mapped_id);
                $gross = Money::fromMachine((string) ($record->payload['gross_amount'] ?? ''));
                if (! $invoice || $gross === null || Money::cmp($gross, '0') === 0 || Money::cmp($invoice->gross_amount, Money::mul(Money::abs($gross), self::FACTOR)) !== 0) {
                    return;
                }
                $new = [];
                foreach (['gross_amount', 'net_amount', 'tax_amount'] as $field) {
                    $new[$field] = $invoice->$field === null ? null : Money::div($invoice->$field, self::FACTOR);
                }
                $fixes[$invoice->id] = $new;
            });

        $allocations = Allocation::where(fn ($q) => $q->whereIn('invoice_id', array_keys($fixes))->orWhereIn('counter_invoice_id', array_keys($fixes)))->get();
        $unsafe = $allocations->reject(fn (Allocation $a) => $a->type === Allocation::TYPE_CREDIT_NOTE && isset($fixes[$a->invoice_id], $fixes[$a->counter_invoice_id]));
        if ($unsafe->isNotEmpty()) {
            $this->error("Ništa nije promijenjeno: {$unsafe->count()} raspodjela nije samo povrat iz istog uvoza i traži ručni pregled.");

            return self::FAILURE;
        }
        $this->line('Faktura za ispravku: '.count($fixes).', raspoređenih povrata: '.$allocations->count());
        if (! $this->option('apply') || $fixes === []) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($fixes, $allocations, $audit) {
            foreach ($fixes as $id => $new) {
                $invoice = Invoice::findOrFail($id);
                $old = $invoice->only(array_keys($new));
                $invoice->forceFill($new)->save();
                $audit->record('invoice.erp_amount_repaired', $invoice, $old, $new, 'Greška uvoza: decimalni zapis pročitan kao hiljade');
            }
            foreach ($allocations as $allocation) {
                $old = ['amount' => $allocation->amount];
                $allocation->forceFill(['amount' => Money::div($allocation->amount, self::FACTOR)])->save();
                $audit->record('allocation.erp_amount_repaired', $allocation, $old, ['amount' => $allocation->amount], 'Greška uvoza: decimalni zapis pročitan kao hiljade');
            }
        });
        $this->info('Ispravljeno.');

        return self::SUCCESS;
    }
}