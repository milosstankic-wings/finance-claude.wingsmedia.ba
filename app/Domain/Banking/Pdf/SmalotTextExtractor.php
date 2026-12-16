<?php

namespace App\Domain\Banking\Pdf;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/**
 * Opšti ekstraktor kroz smalot/pdfparser (čisti PHP, radi na hostingu bez vanjskih alata).
 * Daje pozicionirane tokene pa se tekst renderuje u „layout“ oblik istim renderom kao vlastiti ekstraktor.
 */
final class SmalotTextExtractor
{
    public const NAME = 'pdfparser';

    public function extract(string $path): ?PdfTextResult
    {
        try {
            $config = new Config();
            $config->setRetainImageContent(false);
            $pdf = (new Parser([], $config))->parseFile($path);
            $pages = $pdf->getPages();
            $tokens = [];
            foreach ($pages as $i => $page) {
                foreach ($page->getDataTm() as [$tm, $text]) {
                    if (trim((string) $text) === '') {
                        continue;
                    }
                    $tokens[] = ['page' => $i + 1, 'x' => (float) $tm[4], 'y' => (float) $tm[5], 'text' => (string) $text];
                }
            }
            if ($tokens === []) {
                $text = trim($pdf->getText());

                return $text === '' ? null : new PdfTextResult($text."\n", max(1, count($pages)), self::NAME);
            }

            return new PdfTextResult((new SimplePdfTextExtractor())->render($tokens), count($pages), self::NAME, $tokens);
        } catch (\Throwable) {
            return null;
        }
    }
}
