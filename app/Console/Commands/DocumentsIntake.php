<?php

namespace App\Console\Commands;

use App\Domain\Documents\DocumentPipeline;
use App\Domain\Documents\DocumentService;
use App\Domain\Documents\FileIntake;
use App\Domain\Documents\IntakeException;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Console\Command;

class DocumentsIntake extends Command
{
    protected $signature = 'documents:intake {path : Fajl ili folder sa PDF/JPEG/PNG} {--org= : ID organizacije (podrazumijevano prva)} {--user= : e-mail korisnika koji unosi} {--no-process : Samo prijem, bez obrade}';

    protected $description = 'Prima fajlove iz foldera u inbox dokumenata (za testiranje i masovni unos).';

    public function handle(FileIntake $intake, DocumentService $documents, DocumentPipeline $pipeline): int
    {
        $org = $this->option('org') ? Organization::find($this->option('org')) : Organization::query()->orderByDesc('is_default')->first();
        if ($org === null) {
            $this->error('Organizacija ne postoji.');

            return self::FAILURE;
        }
        $user = $this->option('user') ? User::where('email', $this->option('user'))->first() : null;
        $path = $this->argument('path');
        $files = is_dir($path) ? array_values(array_filter(glob(rtrim($path, '/\\').'/*') ?: [], 'is_file')) : [$path];

        foreach ($files as $file) {
            try {
                $stored = $intake->store($file, $org, $user, FileIntake::SOURCE_UPLOAD);
                if ($stored->duplicateUpload) {
                    $this->warn(basename($file).': isti fajl već postoji (ID '.$stored->id.'), nije napravljen novi zapis.');

                    continue;
                }
                if (! $stored->isQuarantineClean()) {
                    $this->warn(basename($file).': '.$stored->quarantine_note);

                    continue;
                }
                $doc = $documents->createFromFile($stored, $user);
                $done = $this->option('no-process') ? null : $pipeline->run($doc, queueOcr: false);
                $this->info(sprintf('%s → dokument #%d, stranica %d, %s', basename($file), $doc->id, $doc->pages()->count(), $done === null ? 'bez obrade' : ($done ? 'obrađen ('.$doc->refresh()->type.')' : 'čeka OCR')));
            } catch (IntakeException $e) {
                $this->error(basename($file).': '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
