<?php

namespace App\Domain\Ocr;

use App\Jobs\Documents\ProcessOcrJob;
use App\Models\Document;
use App\Models\OcrJob;

/** Pravi OCR posao po stranici kojoj treba OCR i stavlja ga u red (codex 2: nedostupan OCR ne blokira prijem). */
class OcrDispatcher
{
    /** @param  list<int>  $pageNumbers  @return list<OcrJob> */
    public function dispatch(Document $document, array $pageNumbers, bool $queue = true): array
    {
        $jobs = [];
        foreach ($pageNumbers as $pageNo) {
            $existing = $document->ocrJobs()->where('page_no', $pageNo)->whereIn('status', [OcrJob::STATUS_QUEUED, OcrJob::STATUS_LEASED, OcrJob::STATUS_DONE])->first();
            if ($existing) {
                $jobs[] = $existing;

                continue;
            }
            $job = OcrJob::create([
                'document_id' => $document->id,
                'page_no' => $pageNo,
                'adapter' => 'pending',
                'status' => OcrJob::STATUS_QUEUED,
            ]);
            if ($queue) {
                ProcessOcrJob::dispatch($job->id);
            }
            $jobs[] = $job;
        }

        return $jobs;
    }
}
