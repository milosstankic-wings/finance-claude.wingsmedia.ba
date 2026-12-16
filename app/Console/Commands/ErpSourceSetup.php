<?php

namespace App\Console\Commands;

use App\Domain\Erp\PackageSignature;
use App\Models\ErpSource;
use App\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ErpSourceSetup extends Command
{
    protected $signature = 'erp:source {code=pantheon} {--name=PANTHEON} {--driver=connector} {--rotate-secret : Napravi novu tajnu i poništi staru}';

    protected $description = 'Napravi ili ažuriraj ERP izvor i ispiši tajnu za konektor (prikazuje se samo jednom)';

    public function handle(): int
    {
        $org = Organization::where('is_default', true)->first() ?? Organization::first();
        if (! $org) {
            $this->error('Nema organizacije. Prvo pokreni seed.');

            return self::FAILURE;
        }

        $source = ErpSource::firstOrCreate(
            ['code' => $this->argument('code')],
            ['organization_id' => $org->id, 'name' => $this->option('name'), 'driver' => $this->option('driver')]
        );

        $signature = app(PackageSignature::class);
        $secret = $signature->secretFor($source);
        if ($secret === null || $this->option('rotate-secret')) {
            $secret = Str::random(48);
            PackageSignature::storeConfig($source, ['secret' => $secret]);
            $this->info("Izvor '{$source->code}' spreman. Tajna za konektor (upiši je u connector/config.json, ne u chat):");
            $this->line($secret);
        } else {
            $this->info("Izvor '{$source->code}' već postoji i ima tajnu. Za novu: --rotate-secret.");
        }
        $this->line('Krajnja tačka: POST '.rtrim(config('app.url'), '/')."/api/v1/erp/{$source->code}/packages");

        return self::SUCCESS;
    }
}
