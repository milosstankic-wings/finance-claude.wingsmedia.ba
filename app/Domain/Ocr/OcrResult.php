<?php

namespace App\Domain\Ocr;

final class OcrResult
{
    /**
     * @param  list<OcrWord>  $words
     * @param  float|null  $confidence  prosječna pouzdanost 0–1, null ako alat ne daje
     */
    public function __construct(
        public readonly string $text,
        public readonly array $words = [],
        public readonly ?float $confidence = null,
        public readonly ?string $language = null,
        public readonly ?string $message = null,
    ) {}

    public static function empty(string $message): self
    {
        return new self('', [], null, null, $message);
    }

    public function isEmpty(): bool
    {
        return trim($this->text) === '';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'words' => array_map(fn (OcrWord $w) => $w->toArray(), $this->words),
            'confidence' => $this->confidence,
            'language' => $this->language,
            'message' => $this->message,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['text'] ?? ''),
            array_map(fn ($w) => new OcrWord($w['text'], $w['bbox'], $w['confidence'] ?? null), $data['words'] ?? []),
            isset($data['confidence']) ? (float) $data['confidence'] : null,
            $data['language'] ?? null,
            $data['message'] ?? null,
        );
    }
}
