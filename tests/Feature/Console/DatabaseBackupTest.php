<?php

namespace Tests\Feature\Console;

use App\Models\IntegrationHealth;
use App\Models\Organization;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use Tests\TestCase;

/** Kopija baze se pravi, otvara i rotira. Bez RefreshDatabase jer VACUUM ne radi unutar transakcije. */
class DatabaseBackupTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Samo SQLite.');
        }
        $this->storage = sys_get_temp_dir().'/wf-backup-'.uniqid();
        File::makeDirectory($this->storage.'/app/backups', 0700, true);
        $this->app->useStoragePath($this->storage);
        config(['database.connections.sqlite.database' => $this->storage.'/izvor.sqlite']);
        touch($this->storage.'/izvor.sqlite');
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    public function test_backup_is_restorable_and_health_is_recorded(): void
    {
        Organization::create(['name' => 'Kopija test', 'is_default' => true]);

        $this->artisan('db:backup')->assertSuccessful();

        $files = File::glob($this->storage.'/app/backups/baza-*.sqlite');
        $this->assertCount(1, $files);
        $copy = new PDO('sqlite:'.$files[0]);
        $this->assertSame('Kopija test', $copy->query('select name from organizations')->fetchColumn());
        $copy = null;
        $this->assertSame('ok', IntegrationHealth::where('integration', 'backup')->value('status'));
    }

    public function test_rotation_keeps_latest_and_first_of_month_and_never_touches_other_files(): void
    {
        $dir = $this->storage.'/app/backups/';
        $month = now()->subMonthNoOverflow()->format('Y-m');
        foreach (["baza-{$month}-03-053000.sqlite", "baza-{$month}-04-053000.sqlite", "baza-{$month}-05-053000.sqlite", 'prije-uvoza.sqlite'] as $name) {
            touch($dir.$name);
        }

        $this->artisan('db:backup', ['--keep' => 2])->assertSuccessful();

        $this->assertFileExists($dir."baza-{$month}-03-053000.sqlite", 'prva u mjesecu ostaje');
        $this->assertFileDoesNotExist($dir."baza-{$month}-04-053000.sqlite");
        $this->assertFileExists($dir."baza-{$month}-05-053000.sqlite");
        $this->assertFileExists($dir.'prije-uvoza.sqlite');
    }
}
