<?php

namespace App\Console\Commands;

use App\Domain\Erp\PackageIngest;
use App\Models\ErpSource;
use Illuminate\Console\Command;

/**
 * Uvoz iz fajla: JSON paket u istom formatu kao konektor, ili CSV po entitetu (zaglavlje = nazivi polja payload-a, kolona source_id obavezna).
 * Isti ulaz kao API, pa i rezervni put kad konektor ne radi (ARHITEKTURA.md 5.4).
 */
class ErpImportFile extends Command
{
    protected $signature = 'erp:import-file {path} {--source=pantheon} {--entity= : Za CSV: naziv entiteta (partner, invoice_in, ...)} {--delimiter=;}';

    protected $description = 'Uvezi ERP podatke iz JSON paketa ili CSV fajla kroz isti prijem kao konektor';

    public function handle(PackageIngest $ingest): int
    {
        $source = ErpSource::where('code', $this->option('source'))->first();
        if (! $source) {
            $this->error('Nepoznat izvor. Pokreni: php artisan erp:source');

            return self::FAILURE;
        }
        $path = $this->argument('path');
        if (! is_readable($path)) {
            $this->error("Fajl nije čitljiv: $path");

            return self::FAILURE;
        }

        $package = str_ends_with(strtolower($path), '.json') ? $this->fromJson($path) : $this->fromCsv($path, $source);
        if ($package === null) {
            return self::FAILURE;
        }

        $result = $ingest->ingest($source, $package);
        $this->info("Paket {$package['package_id']}: {$result['status']}, novih {$result['new_records']}, već poznatih {$result['skipped_records']}.");

        return self::SUCCESS;
    }

    private function fromJson(string $path): ?array
    {
        $package = json_decode((string) file_get_contents($path), true);
        if (! is_array($package)) {
            $this->error('JSON nije ispravan.');

            return null;
        }

        return $package;
    }

    private function fromCsv(string $path, ErpSource $source): ?array
    {
        $entity = $this->option('entity');
        if (! $entity) {
            $this->error('Za CSV navedi --entity=.');

            return null;
        }
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle, 0, $this->option('delimiter'));
        if (! $header || ! in_array('source_id', $header, true)) {
            $this->error("CSV mora imati zaglavlje sa kolonom 'source_id'.");

            return null;
        }
        $header = array_map(fn ($h) => trim((string) $h, " \t\n\r\0\x0B\xEF\xBB\xBF"), $header);
        $records = [];
        while (($row = fgetcsv($handle, 0, $this->option('delimiter'))) !== false) {
            if ($row === [null]) {
                continue;
            }
            $assoc = array_combine($header, array_pad($row, count($header), null));
            $sourceId = $assoc['source_id'];
            unset($assoc['source_id']);
            // prazno polje se izostavlja: nepoznato nije nula
            $payload = array_filter($assoc, fn ($v) => $v !== null && $v !== '');
            $records[] = ['entity' => $entity, 'source_id' => (string) $sourceId, 'payload' => $payload];
        }
        fclose($handle);

        return [
            'source' => $source->code,
            'package_id' => 'file-'.hash_file('sha256', $path),
            'sequence' => $source->last_sequence + 1,
            'generated_at' => now()->toIso8601String(),
            'records' => $records,
        ];
    }
}
