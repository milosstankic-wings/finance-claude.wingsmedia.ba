<?php

namespace App\Domain\Extraction;

/** Jedno izvučeno polje: vrijednost, pouzdanost 0–1, stranica, pozicija i izvor. Nepoznato = null vrijednost. */
final class Field
{
    public const SOURCE_PDF_TEXT = 'pdf_text';

    public const SOURCE_OCR = 'ocr';

    public const SOURCE_RULES = 'rules';

    public const SOURCE_AI = 'ai';

    public const SOURCE_MANUAL = 'manual';

    /** @param  array{x:int,y:int,w:int,h:int}|null  $bbox */
    public function __construct(
        public readonly string $name,
        public readonly ?string $value,
        public readonly float $confidence,
        public readonly string $source = self::SOURCE_RULES,
        public readonly ?int $pageNo = null,
        public readonly ?array $bbox = null,
    ) {}

    public function withPosition(?int $pageNo, ?array $bbox): self
    {
        return new self($this->name, $this->value, $this->confidence, $this->source, $pageNo, $bbox);
    }
}
