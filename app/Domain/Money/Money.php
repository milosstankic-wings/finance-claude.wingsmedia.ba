<?php

namespace App\Domain\Money;

/**
 * Decimalna aritmetika nad stringovima (bcmath). Nikad float za novac.
 * Iznosi se čuvaju sa 4 decimale, prikazuju sa 2 po pravilima valute.
 */
final class Money
{
    public const SCALE = 4;

    public static function add(string|int|float|null ...$amounts): string
    {
        $sum = '0';
        foreach ($amounts as $a) {
            $sum = bcadd($sum, self::normalize($a), self::SCALE);
        }

        return $sum;
    }

    public static function sub(string|int|float|null $a, string|int|float|null $b): string
    {
        return bcsub(self::normalize($a), self::normalize($b), self::SCALE);
    }

    public static function mul(string|int|float|null $a, string|int|float|null $b, int $scale = self::SCALE): string
    {
        return bcmul(self::normalize($a), self::normalize($b), $scale);
    }

    public static function div(string|int|float|null $a, string|int|float|null $b, int $scale = 8): string
    {
        $b = self::normalize($b);
        if (bccomp($b, '0', self::SCALE) === 0) {
            throw new \DivisionByZeroError('Dijeljenje nulom');
        }

        return bcdiv(self::normalize($a), $b, $scale);
    }

    public static function cmp(string|int|float|null $a, string|int|float|null $b): int
    {
        return bccomp(self::normalize($a), self::normalize($b), self::SCALE);
    }

    public static function isZero(string|int|float|null $a): bool
    {
        return self::cmp($a, '0') === 0;
    }

    public static function min(string|int|float|null ...$amounts): string
    {
        $min = null;
        foreach ($amounts as $a) {
            $a = self::normalize($a);
            if ($min === null || bccomp($a, $min, self::SCALE) < 0) {
                $min = $a;
            }
        }

        return $min ?? '0';
    }

    public static function max(string|int|float|null ...$amounts): string
    {
        $max = null;
        foreach ($amounts as $a) {
            $a = self::normalize($a);
            if ($max === null || bccomp($a, $max, self::SCALE) > 0) {
                $max = $a;
            }
        }

        return $max ?? '0';
    }

    public static function abs(string|int|float|null $a): string
    {
        $a = self::normalize($a);

        return str_starts_with($a, '-') ? substr($a, 1) : $a;
    }

    public static function neg(string|int|float|null $a): string
    {
        return bcmul(self::normalize($a), '-1', self::SCALE);
    }

    /** Zaokruživanje na 2 decimale, polovina od nule (pravilo za KM i EUR). */
    public static function round(string|int|float|null $a, int $decimals = 2): string
    {
        $a = self::normalize($a);
        $factor = bcpow('10', (string) $decimals, 0);
        $scaled = bcmul($a, $factor, self::SCALE);
        $sign = str_starts_with($scaled, '-') ? '-' : '';
        $abs = ltrim($scaled, '-');
        $rounded = bcadd($abs, '0.5', 0);

        return bcdiv($sign.$rounded, $factor, $decimals);
    }

    /**
     * Parsira „1.234,56“, „1,234.56“, „1234.56“, „-12,5“, „(100,00)“. Nepoznato vraća null, nikad nulu (codex 4.1.2).
     */
    public static function parse(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $t = trim(str_replace(["\u{00A0}", ' '], '', $text));
        if ($t === '' || $t === '-') {
            return null;
        }
        $negative = false;
        if (preg_match('/^\((.*)\)$/', $t, $m)) {
            $negative = true;
            $t = $m[1];
        }
        if (str_starts_with($t, '-')) {
            $negative = ! $negative;
            $t = substr($t, 1);
        }
        if (! preg_match('/^[0-9.,]+$/', $t)) {
            return null;
        }
        $lastComma = strrpos($t, ',');
        $lastDot = strrpos($t, '.');
        if ($lastComma !== false && $lastDot !== false) {
            // posljednji separator je decimalni
            $decimalSep = $lastComma > $lastDot ? ',' : '.';
        } elseif ($lastComma !== false) {
            // jedan separator je separator hiljada samo kad su iza njega tačno tri cifre (10.000); 468.5000 je decimalni zapis
            $parts = explode(',', $t);
            $decimalSep = (count($parts) === 2 && strlen($parts[1]) !== 3) ? ',' : null;
        } elseif ($lastDot !== false) {
            $parts = explode('.', $t);
            $decimalSep = (count($parts) === 2 && strlen($parts[1]) !== 3) ? '.' : null;
        } else {
            $decimalSep = null;
        }
        if ($decimalSep === null) {
            $digits = str_replace([',', '.'], '', $t);
            $value = $digits;
        } else {
            $pos = strrpos($t, $decimalSep);
            $int = str_replace([',', '.'], '', substr($t, 0, $pos));
            $frac = substr($t, $pos + 1);
            if (! ctype_digit($frac) || ($int !== '' && ! ctype_digit($int))) {
                return null;
            }
            $value = ($int === '' ? '0' : $int).'.'.$frac;
        }
        if (! is_numeric($value)) {
            return null;
        }

        return bcadd($negative ? '-'.$value : $value, '0', self::SCALE);
    }

    /** Iznos iz drugog sistema (ERP paket): tačka je uvijek decimalna, pa je 10.000 deset. Drugačiji zapis ide kroz parse(). */
    public static function fromMachine(?string $text): ?string
    {
        $t = trim((string) $text);

        return preg_match('/^-?\d+(\.\d+)?$/', $t) ? bcadd($t, '0', self::SCALE) : self::parse($text);
    }

    /** Format 1.234,56 KM (codex: dd.mm.gggg, 1.234,56 KM). */
    public static function format(string|int|float|null $a, ?string $currency = 'BAM', int $decimals = 2): string
    {
        if ($a === null) {
            return 'nedostupno';
        }
        $r = self::round($a, $decimals);
        $negative = str_starts_with($r, '-');
        $r = ltrim($r, '-');
        [$int, $frac] = array_pad(explode('.', $r, 2), 2, '');
        $int = strrev(implode('.', str_split(strrev($int), 3)));
        $out = ($negative ? '−' : '').$int.($decimals > 0 ? ','.str_pad($frac, $decimals, '0') : '');
        $label = match ($currency) {
            'BAM' => 'KM',
            null => '',
            default => $currency,
        };

        return $label === '' ? $out : $out.' '.$label;
    }

    private static function normalize(string|int|float|null $a): string
    {
        if ($a === null || $a === '') {
            return '0.0000';
        }
        if (is_float($a)) {
            // float se prihvata samo iz legacy izvora; odmah se fiksira na 4 decimale
            $a = number_format($a, self::SCALE, '.', '');
        }

        return bcadd((string) $a, '0', self::SCALE);
    }
}
