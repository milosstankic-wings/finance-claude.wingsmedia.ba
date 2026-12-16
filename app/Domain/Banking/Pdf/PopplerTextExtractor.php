<?php

namespace App\Domain\Banking\Pdf;

use Symfony\Component\Process\Process;

/**
 * Ekstrakcija teksta kroz vanjski „pdftotext -layout“ (poppler/xpdf), ako je binarni dostupan.
 * Putanja se podešava u config/banking.php (pdftotext_path); null znači da se ne koristi.
 */
final class PopplerTextExtractor
{
    public const NAME = 'pdftotext';

    public function __construct(private readonly ?string $binary) {}

    public function available(): bool
    {
        return $this->binary !== null && $this->binary !== '' && is_file($this->binary);
    }

    public function extract(string $path): ?PdfTextResult
    {
        if (! $this->available()) {
            return null;
        }
        $process = new Process([$this->binary, '-layout', '-enc', 'UTF-8', $path, '-']);
        $process->setTimeout(60);
        $process->run();
        if (! $process->isSuccessful()) {
            return null;
        }
        $text = str_replace("\r\n", "\n", $process->getOutput());
        if (trim($text) === '') {
            return null;
        }
        $pages = max(1, substr_count($text, "\f"));

        return new PdfTextResult($text, $pages, self::NAME);
    }
}
