<?php

namespace App\Jobs\Documents;

use App\Domain\Documents\DocumentPipeline;
use App\Models\Document;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Obrada dokumenta nakon prijema: tekst, OCR po potrebi, polja, klasifikacija, duplikati. */
class ProcessDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $documentId) {}

    public function handle(DocumentPipeline $pipeline): void
    {
        $document = Document::find($this->documentId);
        if ($document === null || $document->status === Document::STATUS_SPLIT) {
            return;
        }
        $pipeline->run($document);
    }
}
