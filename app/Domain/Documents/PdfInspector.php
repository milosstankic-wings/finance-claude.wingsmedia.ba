<?php

namespace App\Domain\Documents;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Izolovan pristup pdfparser-u: ograničena memorija za dekodiranje, bez slika, svaka greška se hvata.
 * Ništa iz fajla se ne izvršava; PDF se samo čita kao tok bajtova.
 */
class PdfInspector
{
    /** Vraća broj stranica ili null ako PDF nije čitljiv. */
    public function pageCount(string $path): ?int
    {
        try {
            $doc = $this->parser()->parseFile($path);

            return count($doc->getPages());
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Tekstualni sloj po stranici (1-based). Stranica bez teksta vraća ''. Null ako PDF nije čitljiv.
     *
     * @return array<int, string>|null
     */
    public function textPerPage(string $path): ?array
    {
        try {
            $doc = $this->parser()->parseFile($path);
            $out = [];
            foreach ($doc->getPages() as $i => $page) {
                try {
                    $text = $page->getText();
                } catch (Throwable) {
                    $text = '';
                }
                $out[$i + 1] = trim(preg_replace('/[ \t]+/', ' ', str_replace("\r", '', $text)) ?? '');
            }

            return $out;
        } catch (Throwable) {
            return null;
        }
    }

    /** Pregleda početak fajla za aktivni sadržaj. Vraća razlog odbijanja ili null. */
    public function activeContentReason(string $path): ?string
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return 'PDF se ne može otvoriti';
        }
        $chunk = fread($fh, (int) config('documents.pdf_scan_bytes', 1048576)) ?: '';
        fclose($fh);
        foreach (['/JavaScript' => 'JavaScript', '/JS' => 'JavaScript', '/Launch' => 'pokretanje programa', '/EmbeddedFile' => 'ugrađeni fajl'] as $needle => $label) {
            if (preg_match('/'.preg_quote($needle, '/').'(?![A-Za-z])/', $chunk)) {
                return "PDF sadrži aktivni sadržaj ({$label}) i odbijen je. Zatraži čist PDF ili pošalji fotografiju.";
            }
        }

        return null;
    }

    private function parser(): Parser
    {
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit((int) config('documents.pdf_decode_memory_limit', 67108864));
        $config->setIgnoreEncryption(true);

        return new Parser([], $config);
    }
}
