<?php

namespace App\Domain\Extraction;

use App\Models\Document;

interface FieldExtractor
{
    public function name(): string;

    public function available(): bool;

    /** $text je spojeni tekst stranica razdvojen sa "\f". */
    public function extract(Document $document, string $text): FieldSet;
}
