<?php

namespace App\Domain\Banking\Pdf;

/**
 * Rezultat ekstrakcije teksta iz PDF-a: tekst u „layout“ obliku (kolone sačuvane razmacima),
 * broj stranica i naziv ekstraktora koji je uspio.
 */
final class PdfTextResult
{
    /**
     * @param  list<array{page:int,x:float,y:float,text:string}>|null  $tokens  pozicionirani tokeni, ako ih ekstraktor daje
     */
    public function __construct(
        public readonly string $text,
        public readonly int $pages,
        public readonly string $extractor,
        public readonly ?array $tokens = null,
    ) {}
}
