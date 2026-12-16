<?php

namespace App\Domain\Documents;

use App\Domain\Extraction\FieldExtractor;
use App\Domain\Extraction\FieldSet;
use App\Domain\Ocr\OcrDispatcher;
use App\Models\Document;
use App\Models\OcrJob;

/**
 * Tok obrade: tekst → (OCR ako treba) → polja → klasifikacija → duplikati.
 * Dok neka stranica čeka OCR, dokument ostaje u statusu „Zaprimljeno“ i ništa se ne izmišlja.
 */
class DocumentPipeline
{
    /** @param  iterable<FieldExtractor>  $extractors */
    public function __construct(
        private readonly TextExtractor $text,
        private readonly OcrDispatcher $ocr,
        private readonly iterable $extractors,
        private readonly DocumentClassifier $classifier,
        private readonly DuplicateHint $duplicates,
    ) {}

    /** Vraća true kad je obrada završena, false kad čeka OCR. */
    public function run(Document $document, bool $queueOcr = true): bool
    {
        $needOcr = $this->text->extract($document);
        if ($needOcr !== []) {
            $this->ocr->dispatch($document, $needOcr, $queueOcr);
        }

        return $this->continueAfterOcr($document);
    }

    /** Poziva se i nakon završenog OCR posla. */
    public function continueAfterOcr(Document $document): bool
    {
        $document->refresh();
        if ($document->isAwaitingOcr()) {
            return false;
        }
        $failed = $document->ocrJobs()->where('status', OcrJob::STATUS_PERMANENT_FAILURE)->exists();
        $text = $document->fullText();
        if ($text === null) {
            // prekinut OCR ili prazan dokument: bez teksta nema polja ni obaveze (codex test 7)
            return ! $failed;
        }

        $set = new FieldSet;
        foreach ($this->extractors as $extractor) {
            if ($extractor->available()) {
                $set->merge($extractor->extract($document, $text));
            }
        }
        $set->persist($document);
        $this->classifier->classify($document, $set);
        $this->duplicates->mark($document);

        return true;
    }
}
