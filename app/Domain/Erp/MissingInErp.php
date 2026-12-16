<?php

namespace App\Domain\Erp;

use App\Domain\Invoices\InvoiceStatus;
use App\Models\ErpDiscrepancy;
use App\Models\ErpRecord;
use App\Models\ErpSource;
use App\Models\IntegrationHealth;
use App\Models\Invoice;

/**
 * Obrisan dokument se u inkrementalnom čitanju ne vidi. Konektor zato povremeno pošalje spisak svih ID-eva koje pogled
 * trenutno vraća; faktura koja je stigla iz ERP-a, a više nije na spisku, označava se na Kontrolama. Ništa se ne stornira samo.
 */
class MissingInErp
{
    public const FIELD = 'missing';

    /** Entiteti za koje se spisak poredi i smjer fakture. */
    public const DIRECTIONS = ['invoice_out' => 'receivable', 'invoice_in' => 'payable'];

    /** Ako nedostaje više od ovoga, prije je pogrešan pogled ili baza nego toliko obrisanih faktura. */
    private const MAX_MISSING = 5;

    private const MAX_SHARE = 0.1;

    /** @param list<string> $ids */
    public function compare(ErpSource $source, string $entity, array $ids): void
    {
        $listed = array_fill_keys(array_map('strval', $ids), true);
        $received = ErpRecord::where('erp_source_id', $source->id)->where('entity', $entity)->distinct()->pluck('source_id');
        $receivedSet = $received->flip();

        $invoices = Invoice::where('organization_id', $source->organization_id)->where('direction', self::DIRECTIONS[$entity])
            ->whereNotNull('erp_source_id')->whereNotIn('status', InvoiceStatus::CLOSED)->get(['id', 'number', 'erp_source_id'])
            ->filter(fn (Invoice $i) => $receivedSet->has($i->erp_source_id));
        [$present, $missing] = $invoices->partition(fn (Invoice $i) => isset($listed[$i->erp_source_id]));

        $present->pluck('id')->chunk(500)->each(fn ($chunk) => ErpDiscrepancy::where('erp_source_id', $source->id)->where('subject_type', Invoice::class)
            ->whereIn('subject_id', $chunk)->where('field', self::FIELD)->where('status', 'open')
            ->update(['status' => 'resolved', 'resolution' => 'Faktura je ponovo na spisku iz ERP-a', 'updated_at' => now()]));

        if ($missing->count() > max(self::MAX_MISSING, (int) floor($invoices->count() * self::MAX_SHARE))) {
            $this->health($source, 'warning', sprintf('Na spisku iz ERP-a nema %d od %d faktura. To je previše za brisanje, pa ništa nije označeno: provjeri pogled i bazu.', $missing->count(), $invoices->count()));

            return;
        }

        foreach ($missing as $invoice) {
            ErpDiscrepancy::firstOrCreate(
                ['erp_source_id' => $source->id, 'subject_type' => Invoice::class, 'subject_id' => $invoice->id, 'field' => self::FIELD, 'status' => 'open'],
                ['app_value' => $invoice->number, 'erp_value' => null]
            );
        }

        $notArrived = count(array_diff_key($listed, $receivedSet->all()));
        $this->health($source, $notArrived > 0 ? 'warning' : 'ok', $notArrived > 0
            ? sprintf('%d faktura je na spisku iz ERP-a, a nije stiglo u aplikaciju.', $notArrived)
            : sprintf('Spisak upoređen: %d faktura, %d nema više u ERP-u', count($listed), $missing->count()));
    }

    private function health(ErpSource $source, string $status, string $message): void
    {
        IntegrationHealth::updateOrCreate(['integration' => 'erp_'.$source->code.'_spisak'], [
            'status' => $status, 'last_attempt_at' => now(), 'message' => $message,
        ] + ($status === 'ok' ? ['last_success_at' => now()] : []));
    }
}
