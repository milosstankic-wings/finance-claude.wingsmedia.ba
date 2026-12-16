<?php

namespace App\Console\Commands;

use App\Domain\Access\Permissions;
use App\Models\Bank;
use App\Models\Organization;
use App\Models\Scenario;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Prva postavka prave aplikacije: firma, direktor, uloge, scenariji i banke. Bez ijednog demo podatka. */
class AppSetup extends Command
{
    protected $signature = 'app:setup';

    protected $description = 'Pripremi praznu aplikaciju za prave podatke (firma i prvi korisnik, bez demo podataka)';

    public function handle(): int
    {
        if (Organization::query()->exists() || User::query()->exists()) {
            $this->error('Baza nije prazna (ima firmu ili korisnike). Ova komanda radi samo na praznoj bazi, da se pravi i demo podaci nikad ne pomiješaju.');

            return self::FAILURE;
        }
        $company = trim((string) $this->ask('Naziv firme', 'Wings Media d.o.o. Brčko'));
        $taxId = preg_replace('/\D/', '', (string) $this->ask('JIB firme (13 cifara)'));
        $name = trim((string) $this->ask('Ime i prezime direktora'));
        $email = mb_strtolower(trim((string) $this->ask('Mejl za prijavu')));
        if (! mb_check_encoding($company.$name, 'UTF-8')) {
            $this->error('Naziv ili ime sadrži oštećen znak (dešava se kad se u terminalu obriše č ili ć). Ništa nije upisano, pokreni ponovo.');

            return self::FAILURE;
        }
        if ($company === '' || $name === '' || strlen($taxId) !== 13 || ! filter_var($email, FILTER_VALIDATE_EMAIL) || str_ends_with($email, '@demo.local')) {
            $this->error('Naziv, ime, JIB od 13 cifara i ispravan mejl su obavezni. Ništa nije upisano.');

            return self::FAILURE;
        }
        $password = (string) $this->secret('Lozinka (najmanje 12 znakova, ne vidi se dok kucaš)');
        if (mb_strlen($password) < 12 || $password !== (string) $this->secret('Ponovi lozinku')) {
            $this->error('Lozinka je kraća od 12 znakova ili se ponovljena razlikuje. Ništa nije upisano.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($company, $taxId, $name, $email, $password) {
            $this->callSilent('db:seed', ['--class' => RolesSeeder::class, '--force' => true]);
            $org = Organization::create(['name' => $company, 'tax_id' => $taxId, 'is_default' => true]);
            User::create(['name' => $name, 'email' => $email, 'password' => $password, 'organization_id' => $org->id, 'job_title' => 'Direktor'])
                ->syncRoles([Permissions::ROLE_DIREKTOR]);
            Bank::ensureDefaults();
            foreach ([['conservative', 'Konzervativni', 14, 'uključene', 'isključeni'], ['expected', 'Očekivani', 7, 'uključene', 'uključeni'], ['optimistic', 'Optimistični', 0, 'isključene', 'uključeni']] as [$code, $label, $late, $probable, $estimated]) {
                Scenario::create(['organization_id' => $org->id, 'code' => $code, 'name' => $label, 'is_default' => $code === 'expected',
                    'assumptions' => ['naplata_kasni_dana' => $late, 'vjerovatne_obaveze' => $probable, 'procijenjeni_prilivi' => $estimated]]);
            }
        });
        $this->info('Aplikacija je spremna. Prijavi se i odmah uključi potvrdu u dva koraka. Bankovne račune dodaj sa: php artisan banking:add-account');

        return self::SUCCESS;
    }
}
