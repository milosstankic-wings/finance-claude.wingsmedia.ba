<?php

namespace App\Domain\Erp;

use App\Models\ErpDiscrepancy;
use App\Models\ErpRecord;
use App\Models\ErpSource;
use App\Models\FxRate;
use App\Models\Partner;
use App\Models\PeriodLock;
use Illuminate\Support\Str;

/**
 * Mapiranje ERP zapisa u domen. U ovom ciklusu: partneri, kursna lista, zaključani periodi.
 * Fakture, otvorene stavke i zbirovi ostaju u erp_records (map_status pending) dok se ne potvrdi
 * mapa polja s Tarikom i Ilijom (docs/PANTHEON.md); aplikacija ih prikazuje kao „iz ERP-a, nemapirano“.
 */
class ErpMapper
{
    public function __construct(private readonly ErpInvoiceMapper $invoices) {}

    public function map(ErpSource $source, ErpRecord $record): void
    {
        $result = match ($record->entity) {
            'partner' => $this->mapPartner($source, $record),
            'fx_rate' => $this->mapFxRate($record),
            'period_lock' => $this->mapPeriodLock($source, $record),
            'invoice_in' => $this->invoices->mapInvoice($source, $record, 'payable'),
            'invoice_out' => $this->invoices->mapInvoice($source, $record, 'receivable'),
            'open_item' => $this->invoices->mapOpenItem($source, $record),
            default => ['status' => 'pending'],
        };
        $record->update(['map_status' => $result['status'], 'mapped_type' => $result['type'] ?? null, 'mapped_id' => $result['id'] ?? null]);
    }

    private function mapPartner(ErpSource $source, ErpRecord $record): array
    {
        $p = $record->payload;
        $name = trim((string) ($p['name'] ?? ''));
        if ($name === '') {
            return ['status' => 'discrepancy'];
        }
        $taxId = isset($p['tax_id']) ? preg_replace('/\D/', '', (string) $p['tax_id']) : null;
        if ($taxId !== null && (strlen($taxId) < 8 || trim($taxId, '0') === '')) {
            $taxId = null; // „0“, „-“ i slične popune nisu JIB; po njima se partneri ne smiju spajati
        }

        $partner = Partner::where('organization_id', $source->organization_id)->where('erp_source_id', $record->source_id)->first()
            ?? ($taxId ? Partner::where('organization_id', $source->organization_id)->where('tax_id', $taxId)->first() : null)
            // Po nazivu samo partner koji još nije vezan za ERP: dvije firme istog naziva se ne spajaju.
            ?? Partner::where('organization_id', $source->organization_id)->where('normalized_name', Str::of($name)->ascii()->lower()->squish())->whereNull('erp_source_id')->first();

        if ($partner && $partner->erp_source_id !== null && $partner->erp_source_id !== $record->source_id) {
            // Druga šifra iste firme (isti JIB): vodi na istog partnera, a naziv i šifra prve ostaju.
            $partner->fill(['is_supplier' => $partner->is_supplier || ! empty($p['is_supplier']), 'is_customer' => $partner->is_customer || ! empty($p['is_customer'])])->save();

            return ['status' => 'mapped', 'type' => Partner::class, 'id' => $partner->id];
        }

        $attrs = [
            'name' => $name,
            'normalized_name' => (string) Str::of($name)->ascii()->lower()->squish(),
            'tax_id' => $taxId ?: null,
            'vat_id' => $p['vat_id'] ?? null,
            'country' => $p['country'] ?? null,
            'address' => $p['address'] ?? null,
            'email' => $p['email'] ?? null,
            'is_supplier' => (bool) ($p['is_supplier'] ?? false),
            'is_customer' => (bool) ($p['is_customer'] ?? false),
            'erp_source_id' => $record->source_id,
        ];

        if (! $partner) {
            $partner = Partner::create(['organization_id' => $source->organization_id] + $attrs);

            return ['status' => 'mapped', 'type' => Partner::class, 'id' => $partner->id];
        }

        // Razlika u JIB-u između aplikacije i ERP-a nije tiha izmjena: ostaje vidljiva dok je neko ne riješi.
        if ($partner->tax_id && $taxId && $partner->tax_id !== $taxId) {
            ErpDiscrepancy::create([
                'erp_source_id' => $source->id, 'erp_record_id' => $record->id, 'subject_type' => Partner::class, 'subject_id' => $partner->id,
                'field' => 'tax_id', 'app_value' => $partner->tax_id, 'erp_value' => $taxId,
            ]);

            return ['status' => 'discrepancy', 'type' => Partner::class, 'id' => $partner->id];
        }
        $partner->fill(array_filter($attrs, fn ($v) => $v !== null));
        $partner->save();

        return ['status' => 'mapped', 'type' => Partner::class, 'id' => $partner->id];
    }

    private function mapFxRate(ErpRecord $record): array
    {
        $p = $record->payload;
        if (empty($p['date']) || empty($p['currency']) || ! isset($p['rate_to_bam'])) {
            return ['status' => 'discrepancy'];
        }
        $rate = FxRate::updateOrCreate(
            ['rate_date' => $p['date'], 'currency' => strtoupper($p['currency']), 'source' => 'erp'],
            ['rate_to_bam' => (string) $p['rate_to_bam']]
        );

        return ['status' => 'mapped', 'type' => FxRate::class, 'id' => $rate->id];
    }

    private function mapPeriodLock(ErpSource $source, ErpRecord $record): array
    {
        $p = $record->payload;
        if (empty($p['period_start']) || empty($p['period_end'])) {
            return ['status' => 'discrepancy'];
        }
        $lock = PeriodLock::updateOrCreate(
            ['organization_id' => $source->organization_id, 'period_start' => $p['period_start']],
            ['period_end' => $p['period_end'], 'source' => 'erp', 'locked_at' => $p['locked_at'] ?? now()]
        );

        return ['status' => 'mapped', 'type' => PeriodLock::class, 'id' => $lock->id];
    }
}
