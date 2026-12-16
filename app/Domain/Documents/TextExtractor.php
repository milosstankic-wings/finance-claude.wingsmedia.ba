<?php

namespace App\Domain\Documents;

use App\Models\Document;
use App\Models\DocumentPage;

/**
 * Tekstualni sloj PDF-a po stranici; stranice bez teksta i slike idu na OCR (codex 4.1.2).
 *
 * Vraća listu brojeva stranica kojima treba OCR.
 */
class TextExtractor
{
    public function __construct(
        private readonly PdfInspector $pdf,
        private readonly ImageQuality $quality,
    ) {}

    /** @return list<int> stranice kojima treba OCR */
    public function extract(Document $document): array
    {
        $file = $document->file;
        $minChars = (int) config('documents.min_text_chars', 20);
        $needOcr = [];

        if ($file->isPdf()) {
            $texts = $this->pdf->textPerPage($file->absolutePath()) ?? [];
            foreach ($document->pages()->get() as $page) {
                $text = $texts[$page->source_page_no ?? $page->page_no] ?? '';
                if (mb_strlen(trim($text)) >= $minChars) {
                    $page->update(['text' => $text, 'text_source' => 'pdf_text']);
                } else {
                    $page->update(['text' => null, 'text_source' => null]);
                    $needOcr[] = $page->page_no;
                }
            }

            return $needOcr;
        }

        foreach ($document->pages()->get() as $page) {
            /** @var DocumentPage $page */
            $warnings = $this->quality->analyze($file->absolutePath());
            $page->update(['text' => null, 'text_source' => null, 'quality_warnings' => $warnings === [] ? null : $warnings]);
            $needOcr[] = $page->page_no;
        }

        return $needOcr;
    }
}
