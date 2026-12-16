<?php

namespace App\Console\Commands;

use App\Domain\Ocr\OcrAdapter;
use App\Jobs\Documents\ProcessOcrJob;
use App\Models\OcrJob;
use Illuminate\Console\Command;

class DocumentsOcrRun extends Command
{
    protected $signature = 'documents:ocr-run {--limit=10 : Najviše poslova u jednom prolazu}';

    protected $description = 'Obrađuje OCR poslove iz reda lokalnim adapterom ako je dostupan.';

    public function handle(OcrAdapter $adapter): int
    {
        if (! $adapter->available()) {
            $this->warn('Lokalni OCR nije dostupan (tesseract nije nađen). Poslovi ostaju u redu za privatnog radnika; ručni unos radi.');

            return self::SUCCESS;
        }
        $this->info('OCR adapter: '.$adapter->name().' '.($adapter->version() ?? ''));
        $jobs = OcrJob::where('status', OcrJob::STATUS_QUEUED)->orderBy('id')->limit((int) $this->option('limit'))->get();
        foreach ($jobs as $job) {
            (new ProcessOcrJob($job->id))->handle($adapter, app(\App\Domain\Ocr\WorkerQueue::class), app(\App\Domain\Ocr\PageRenderer::class), app(\App\Domain\Documents\DocumentPipeline::class));
            $job->refresh();
            $this->line(sprintf('OCR posao #%d (dokument %d, stranica %d): %s', $job->id, $job->document_id, $job->page_no, $job->status));
        }
        $this->info('Obrađeno: '.$jobs->count());

        return self::SUCCESS;
    }
}
