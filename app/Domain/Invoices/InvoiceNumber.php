<?php

namespace App\Domain\Invoices;

/**
 * Normalizacija broja fakture za ključ duplikata: „26 3000 000125“, „26-3000-125“ i „26/3000/000125“ daju isti ključ.
 */
final class InvoiceNumber
{
    public static function normalize(?string $number): string
    {
        if ($number === null) {
            return '';
        }
        $text = mb_strtoupper(trim($number));
        // Separatori: razmak, kosa crta, crtica, podvlaka, tačka, zarez, dvotačka, obrnuta kosa crta
        $segments = preg_split('/[\s\/\-_.,:\\\\]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($segments as $segment) {
            if (ctype_digit($segment)) {
                $segment = ltrim($segment, '0');
                $segment = $segment === '' ? '0' : $segment;
            } else {
                // kombinacija slova i cifara: ukloni vodeće nule unutar cifarskih grupa (npr. RN000125 → RN125)
                $segment = preg_replace_callback('/(?<![0-9])0+([0-9])/', fn ($m) => $m[1], $segment) ?? $segment;
            }
            $out[] = $segment;
        }

        return implode('/', $out);
    }

    public static function fiscalYear(?\DateTimeInterface $issueDate): int
    {
        return (int) ($issueDate?->format('Y') ?? now()->format('Y'));
    }
}
