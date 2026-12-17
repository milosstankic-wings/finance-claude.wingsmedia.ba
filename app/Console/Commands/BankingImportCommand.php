<?php

namespace App\Console\Commands;

use App\Domain\Banking\ImportException;
use App\Domain\Banking\Parsers\ParseException;
use App\Domain\Banking\StatementImportService;
use App\Domain\Banking\TransferMatcher;
use App\Models\BankAccount;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Ručni masovni uvoz izvoda: php artisan banking:import "D:\izvodi\*.pdf" --account=NLB KM
 * Putanja može biti fajl, folder (sa svim podfolderima) ili glob. Svaki fajl prolazi iste kontrole kao uvoz iz mejla.
 */
class BankingImportCommand extends Command
{
    protected $signature = 'banking:import {path : fajl, folder ili glob}
        {--account= : naziv, broj računa ili IBAN računa kad ga izvod ne nosi (npr. CSV)}
        {--create-accounts : otvori račune firme koji su na izvodima, a nema ih u aplikaciji}
        {--user= : e-mail korisnika u čije ime se uvozi}
        {--no-match : ne pokreći uparivanje transfera poslije uvoza}';

    protected $description = 'Uvoz bankovnih izvoda (PDF, CSV) sa kontrolama i prihvatanjem';

    public function handle(TransferMatcher $matcher): int
    {
        // Eksplicitna fabrika: podrazumijevani registar parsera i redoslijed PDF ekstraktora (kontejner bi napravio prazan registar).
        $service = StatementImportService::make();
        $files = $this->resolveFiles($this->argument('path'));
        if ($files === []) {
            $this->error('Nema fajlova za uvoz na putanji: '.$this->argument('path'));

            return self::FAILURE;
        }
        $hint = null;
        if ($this->option('account')) {
            $needle = $this->option('account');
            $hint = BankAccount::query()
                ->where('name', $needle)->orWhere('account_number', $needle)
                ->orWhereRaw('replace(coalesce(iban, \'\'), \' \', \'\') = ?', [str_replace(' ', '', $needle)])
                ->first();
            if (! $hint) {
                $this->error("Račun nije pronađen: $needle");

                return self::FAILURE;
            }
        }
        $user = $this->option('user') ? User::where('email', $this->option('user'))->first() : null;

        $summary = ['accepted' => 0, 'needs_review' => 0, 'duplicate' => 0, 'error' => 0];
        $orgIds = [];
        if ($this->option('create-accounts')) {
            foreach ($service->createMissingAccounts($files) as $account) {
                $this->info("Otvoren račun: {$account->name}");
            }
        }
        foreach ($service->importOrder($files) as $key) {
            $file = $files[$key];
            try {
                $statement = $service->import($file, $hint, $user, 'upload');
                $outcome = $statement->import_outcome ?? $statement->status;
                $summary[$outcome] = ($summary[$outcome] ?? 0) + 1;
                $orgIds[$statement->bankAccount->organization_id] = true;
                $this->line(sprintf('%-12s %s  → izvod %s/%s (%s)', $outcome, basename($file), $statement->fiscal_year, $statement->statement_number, $statement->bankAccount->name));
                if ($outcome === 'needs_review') {
                    foreach ($statement->control_results as $r) {
                        if ($r['ok'] === false) {
                            $this->warn('   ✗ '.$r['message'].($r['expected'] !== null ? " (očekivano {$r['expected']}, nađeno {$r['actual']})" : ''));
                        }
                    }
                }
            } catch (ImportException|ParseException|\RuntimeException $e) {
                $summary['error']++;
                $this->error(sprintf('%-12s %s  → %s', 'greška', basename($file), $e->getMessage()));
            }
        }
        if (! $this->option('no-match')) {
            foreach (array_keys($orgIds) as $orgId) {
                $m = $matcher->match($orgId);
                $this->line("Uparivanje (org $orgId): interni prenosi {$m['internal_transfers']}, konverzije {$m['fx_conversions']}");
            }
        }
        $this->info(sprintf('Prihvaćeno %d, na provjeru %d, duplikata %d, grešaka %d.', $summary['accepted'], $summary['needs_review'], $summary['duplicate'], $summary['error']));

        return $summary['error'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<string> */
    private function resolveFiles(string $path): array
    {
        if (is_dir($path)) {
            $files = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (in_array(strtolower($file->getExtension()), ['pdf', 'csv'], true)) {
                    $files[] = $file->getPathname();
                }
            }
        } elseif (is_file($path)) {
            $files = [$path];
        } else {
            $files = glob($path) ?: [];
        }
        sort($files, SORT_NATURAL);

        return array_values(array_filter($files, 'is_file'));
    }
}
