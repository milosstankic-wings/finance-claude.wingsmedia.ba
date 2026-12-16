<?php

namespace App\Domain\Documents\Support;

/**
 * Pravi minimalan važeći PDF sa tekstualnim slojem (čisti PHP, Helvetica). Služi za demo i testove.
 * Tekst je ograničen na WinAnsi znakove; dijakritike se ne garantuju.
 */
final class MinimalPdf
{
    /** @param  list<string>  $pagesText  tekst po stranici; redovi razdvojeni sa "\n" */
    public static function build(array $pagesText, bool $withJavaScript = false): string
    {
        $objects = [];
        $objects[] = '<< /Type /Catalog /Pages 2 0 R'.($withJavaScript ? ' /OpenAction << /S /JavaScript /JS (app.alert\(1\)) >>' : '').' >>';
        $pageIds = [];
        $n = count($pagesText);
        $firstPageId = 4; // 1 catalog, 2 pages, 3 font
        for ($i = 0; $i < $n; $i++) {
            $pageIds[] = $firstPageId + $i * 2;
        }
        $objects[] = '<< /Type /Pages /Kids ['.implode(' ', array_map(fn ($id) => "$id 0 R", $pageIds)).'] /Count '.$n.' >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        foreach ($pagesText as $i => $text) {
            $pageId = $pageIds[$i];
            $contentId = $pageId + 1;
            $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents $contentId 0 R >>";
            $lines = preg_split('/\R/', $text) ?: [];
            $stream = "BT /F1 11 Tf 50 790 Td 14 TL\n";
            foreach ($lines as $line) {
                $stream .= '('.self::escape(self::toWinAnsi($line)).") Tj T*\n";
            }
            $stream .= "ET\n";
            $objects[] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
        }

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($out);
            $out .= ($i + 1)." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref\n0 '.(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }
        $out .= '<< /Size '.(count($objects) + 1)." /Root 1 0 R >>\n"; // trailer bez ključne riječi je nevažeći; vidi dolje
        $out = str_replace('xref\n', "xref\n", $out);
        $out = preg_replace('/<< \/Size (\d+) \/Root 1 0 R >>\n$/', "trailer\n<< /Size $1 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n", $out) ?? $out;

        return $out;
    }

    private static function escape(string $s): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    private static function toWinAnsi(string $s): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s);

        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) ?? $s : $converted;
    }
}
