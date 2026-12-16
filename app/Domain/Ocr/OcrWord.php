<?php

namespace App\Domain\Ocr;

final class OcrWord
{
    /**
     * @param  array{x:int,y:int,w:int,h:int}  $bbox  pozicija u pikselima izvorne slike
     */
    public function __construct(
        public readonly string $text,
        public readonly array $bbox,
        public readonly ?float $confidence = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['text' => $this->text, 'bbox' => $this->bbox, 'confidence' => $this->confidence];
    }
}
