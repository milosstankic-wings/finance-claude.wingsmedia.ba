<?php

namespace App\Domain\Erp;

use App\Models\ErpPackage;
use App\Models\ErpRecord;
use App\Models\ErpSource;
use App\Models\IntegrationHealth;
use Illuminate\Support\Facades\DB;

/**
 * Prijem paketa: idempotentno po package_id, zapisi jedinstveni po (izvor, entitet, source_id, checksum).
 * Mapiranje u domen radi ErpMapper odvojeno; ovdje se samo pouzdano sačuva ono što je stiglo.
 */
class PackageIngest
{
    public function __construct(private readonly ErpMapper $mapper) {}

    /** @return array{package: ErpPackage, status: string, new_records: int, skipped_records: int} */
    public function ingest(ErpSource $source, array $package): array
    {
        $errors = PackageFormat::validate($package);
        if ($errors !== []) {
            throw new InvalidPackage(implode(' ', $errors));
        }

        return DB::transaction(function () use ($source, $package) {
            $existing = ErpPackage::where('erp_source_id', $source->id)->where('package_id', $package['package_id'])->lockForUpdate()->first();
            if ($existing) {
                return ['package' => $existing, 'status' => 'duplicate', 'new_records' => 0, 'skipped_records' => count($package['records'])];
            }

            $pkg = ErpPackage::create([
                'erp_source_id' => $source->id,
                'package_id' => $package['package_id'],
                'sequence' => $package['sequence'],
                'checksum' => PackageFormat::packageChecksum($package),
                'record_count' => count($package['records']),
                'status' => 'received',
                'received_at' => now(),
            ]);

            $new = 0;
            $skipped = 0;
            foreach ($package['records'] as $r) {
                $checksum = PackageFormat::recordChecksum($r);
                $already = ErpRecord::where('erp_source_id', $source->id)
                    ->where('entity', $r['entity'])->where('source_id', (string) $r['source_id'])->where('checksum', $checksum)->exists();
                if ($already) {
                    $skipped++;

                    continue;
                }
                $record = ErpRecord::create([
                    'erp_package_id' => $pkg->id,
                    'erp_source_id' => $source->id,
                    'entity' => $r['entity'],
                    'source_id' => (string) $r['source_id'],
                    'source_version' => $r['source_version'] ?? null,
                    'source_modified_at' => $r['modified_at'] ?? null,
                    'checksum' => $checksum,
                    'payload' => $r['payload'],
                ]);
                $this->mapper->map($source, $record);
                $new++;
            }

            $gap = $package['sequence'] > $source->last_sequence + 1 && $source->last_sequence > 0;
            $source->last_sequence = max($source->last_sequence, $package['sequence']);
            $source->last_package_at = now();
            $source->save();

            $pkg->update(['status' => 'applied', 'applied_at' => now(), 'error' => $gap ? 'Upozorenje: preskočen redni broj paketa (moguć gubitak).' : null]);

            IntegrationHealth::updateOrCreate(['integration' => 'erp_'.$source->code], [
                'status' => $gap ? 'warning' : 'ok',
                'last_success_at' => now(),
                'last_attempt_at' => now(),
                'message' => $gap ? 'Preskočen redni broj paketa' : "Paket {$package['package_id']}: $new novih, $skipped već poznatih zapisa",
            ]);

            return ['package' => $pkg, 'status' => 'applied', 'new_records' => $new, 'skipped_records' => $skipped];
        });
    }
}
