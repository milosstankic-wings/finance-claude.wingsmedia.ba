<?php

namespace App\Console\Commands;

use App\Models\IntegrationHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Dnevna konzistentna kopija SQLite baze (VACUUM INTO radi i dok je aplikacija u upotrebi), s provjerom da se kopija otvara
 * i da ima isti broj zapisa. Kopija je na istom serveru: štiti od greške u podacima, ne od gubitka servera.
 */
class DatabaseBackup extends Command
{
    private const TABLES = ['transactions', 'statements', 'invoices', 'allocations', 'partners'];

    protected $signature = 'db:backup {--keep=14 : Koliko posljednjih dnevnih kopija ostaje; prva u mjesecu ostaje godinu dana}';

    protected $description = 'Pravi i provjerava dnevnu kopiju SQLite baze u storage/app/backups.';

    public function handle(): int
    {
        $file = null;
        try {
            if (DB::connection()->getDriverName() !== 'sqlite') {
                throw new RuntimeException('Komanda radi samo za SQLite; za MySQL koristi mysqldump.');
            }
            $dir = storage_path('app/backups');
            if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
                throw new RuntimeException('Folder za kopije se ne može napraviti.');
            }
            $target = $dir.'/baza-'.now('Europe/Sarajevo')->format('Y-m-d-His').'.sqlite';
            if (file_exists($target)) {
                throw new RuntimeException('Kopija s istim vremenom već postoji.');
            }
            $file = $target; // odavde je fajl naš i pri grešci se uklanja
            $before = $this->counts(DB::connection()->getPdo());
            DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($file));
            chmod($file, 0600);
            $this->verify($file, $before);
            $removed = $this->rotate($dir, max(1, (int) $this->option('keep')));
        } catch (Throwable $e) {
            if ($file !== null && is_file($file)) {
                @unlink($file); // nedovršena kopija ne smije izgledati kao ispravna
            }
            IntegrationHealth::updateOrCreate(['integration' => 'backup'], ['status' => 'error', 'last_attempt_at' => now(), 'message' => 'Kopija baze nije uspjela: '.mb_substr($e->getMessage(), 0, 180)]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $size = number_format(filesize($file) / 1048576, 1, ',', '.');
        IntegrationHealth::updateOrCreate(['integration' => 'backup'], ['status' => 'ok', 'last_attempt_at' => now(), 'last_success_at' => now(), 'message' => "Kopija provjerena, {$size} MB"]);
        $this->info(basename($file)." ({$size} MB), provjerena; uklonjeno starih: {$removed}.");

        return self::SUCCESS;
    }

    /** @return array<string, int> */
    private function counts(PDO $pdo): array
    {
        $counts = [];
        foreach (self::TABLES as $table) {
            $counts[$table] = (int) $pdo->query("select count(*) from {$table}")->fetchColumn();
        }

        return $counts;
    }

    /** @param array<string, int> $before */
    private function verify(string $file, array $before): void
    {
        $copy = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $check = $copy->query('pragma integrity_check')->fetchColumn();
        $after = $this->counts($copy);
        $copy = null;
        foreach ($before as $table => $count) {
            // Između brojanja i kopiranja mogao je stići novi zapis; manje zapisa nego prije nije dozvoljeno.
            if ($check !== 'ok' || $after[$table] < $count) {
                unlink($file);
                throw new RuntimeException('Kopija nije prošla provjeru ispravnosti.');
            }
        }
    }

    /** Uklanja samo fajlove koje je napravila ova komanda. */
    private function rotate(string $dir, int $keep): int
    {
        $files = array_values(array_filter(glob($dir.'/baza-*.sqlite') ?: [], fn ($f) => preg_match('/^baza-\d{4}-\d{2}-\d{2}-\d{6}\.sqlite$/', basename($f))));
        sort($files);
        $monthly = [];
        foreach ($files as $f) {
            $monthly[substr(basename($f), 5, 7)] ??= $f;
        }
        $yearAgo = Carbon::now()->subYear()->format('Y-m');
        $monthly = array_filter($monthly, fn ($month) => $month >= $yearAgo, ARRAY_FILTER_USE_KEY);
        $remove = array_diff(array_slice($files, 0, max(0, count($files) - $keep)), $monthly);
        array_map('unlink', $remove);

        return count($remove);
    }
}
