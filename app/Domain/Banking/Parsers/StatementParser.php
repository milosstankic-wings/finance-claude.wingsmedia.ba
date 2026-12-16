<?php

namespace App\Domain\Banking\Parsers;

use App\Domain\Banking\Dto\StatementDraft;

/**
 * Parser izvoda po banci, formatu i verziji. Ulaz je tekst (PDF tekst u layout obliku, CSV sadržaj)
 * i meta podaci (npr. 'filename', 'mime', 'extractor', 'account_hint').
 */
interface StatementParser
{
    public function name(): string;

    /** @param array<string, mixed> $meta */
    public function supports(string $text, array $meta): bool;

    /**
     * @param  array<string, mixed>  $meta
     *
     * @throws ParseException kad format jeste prepoznat ali sadržaj ne može da se pročita pouzdano
     */
    public function parse(string $text, array $meta): StatementDraft;
}
