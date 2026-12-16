<?php

namespace App\Domain\Ocr;

/** Nema OCR-a: prijem radi, polja ostaju prazna, korisnik unosi ručno (codex 2: ručni unos uvijek radi). */
class NullAdapter implements OcrAdapter
{
    public const MESSAGE = 'OCR nije dostupan, ručni unos.';

    public function name(): string
    {
        return 'null';
    }

    public function version(): ?string
    {
        return null;
    }

    public function available(): bool
    {
        return false;
    }

    public function recognize(string $imagePath, array $options = []): OcrResult
    {
        return OcrResult::empty(self::MESSAGE);
    }
}
