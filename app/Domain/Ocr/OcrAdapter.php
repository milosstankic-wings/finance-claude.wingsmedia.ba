<?php

namespace App\Domain\Ocr;

interface OcrAdapter
{
    public function name(): string;

    public function version(): ?string;

    public function available(): bool;

    /**
     * @param  array{languages?: list<string>, dpi?: int}  $options
     */
    public function recognize(string $imagePath, array $options = []): OcrResult;
}
