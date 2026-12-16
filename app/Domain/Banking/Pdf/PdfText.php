<?php

namespace App\Domain\Banking\Pdf;

/**
 * Ekstrakcija teksta iz PDF izvoda. Redoslijed: vlastiti ekstraktor (potvrđen na NLB AS-PDF formatu, bez vanjskih alata),
 * zatim pdftotext ako je podešen, zatim smalot/pdfparser. Rezultat pamti koji ekstraktor je uspio.
 */
class PdfText
{
    public function __construct(
        private readonly SimplePdfTextExtractor $simple,
        private readonly PopplerTextExtractor $poppler,
        private readonly SmalotTextExtractor $smalot,
    ) {}

    public static function make(?string $pdftotextPath = null): self
    {
        return new self(new SimplePdfTextExtractor(), new PopplerTextExtractor($pdftotextPath ?? config('banking.pdftotext_path')), new SmalotTextExtractor());
    }

    public function extract(string $path): PdfTextResult
    {
        foreach ([$this->simple, $this->poppler, $this->smalot] as $extractor) {
            $result = $extractor->extract($path);
            if ($result !== null && trim($result->text) !== '') {
                return $result;
            }
        }

        throw new \RuntimeException('Iz PDF-a nije moguće izvući tekst (ni vlastiti ekstraktor, ni pdftotext, ni pdfparser). Skeniran izvod traži OCR ili ručni unos.');
    }
}
