<?php

namespace App\Jobs\Documents;

use App\Domain\Documents\DocumentPipeline;
use App\Domain\Ocr\OcrAdapter;
use App\Domain\Ocr\PageRenderer;
use App\Domain\Ocr\WorkerQueue;
use App\Models\DocumentPage;
use App\Models\OcrJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Pokušava lokalni OCR adapter. Ako nije dostupan, posao ostaje u redu (queued) za privatnog radnika.
 */
class ProcessOcrJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $ocrJobId) {}

    public function handle(OcrAdapter $adapter, WorkerQueue $queue, PageRenderer $renderer, DocumentPipeline $pipeline): void
    {
        $job = OcrJob::find($this->ocrJobId);
        if ($job === null || ! in_array($job->status, [OcrJob::STATUS_QUEUED], true)) {
            return;
        }
        if (! $adapter->available()) {
            // ostaje queued: radnik će ga preuzeti; prijem nije blokiran
            $job->update(['adapter' => 'worker', 'error' => 'Lokalni OCR nije dostupan, čeka radnika.']);

            return;
        }

        $leased = $queue->lease(1, $adapter->name());
        $job = collect($leased)->firstWhere('id', $job->id);
        if ($job === null) {
            return;
        }

        $page = DocumentPage::where('document_id', $job->document_id)->where('page_no', $job->page_no)->first();
        if ($page === null) {
            $queue->fail($job, 'Stranica ne postoji.', $job->lease_token);

            return;
        }

        $rendered = null;
        try {
            $rendered = $renderer->render($page);
            $result = $adapter->recognize($rendered['path']);
            if ($result->isEmpty() && $result->message !== null && ! str_contains($result->message, 'nije dostupan')) {
                $queue->fail($job, $result->message, $job->lease_token);
            } else {
                $queue->complete($job, $job->lease_token, $result, $adapter->version());
                $page->update(['text' => $result->text, 'text_source' => 'ocr']);
            }
        } catch (Throwable $e) {
            $queue->fail($job, $e->getMessage(), $job->lease_token);
        } finally {
            if ($rendered !== null && $rendered['temporary'] && is_file($rendered['path'])) {
                @unlink($rendered['path']);
            }
        }

        $pipeline->continueAfterOcr($page->document);
    }
}
