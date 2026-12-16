<?php

namespace App\Domain\Inventory;

/** Prikaz količine bez prelaska kroz float: 1234.500 → 1.234,5; null je „nepoznato“, ne nula. */
class Quantity
{
    public static function format(?string $value): string
    {
        if ($value === null) {
            return 'nepoznato';
        }
        $value = bcadd($value, '0', 3);
        [$int, $dec] = explode('.', ltrim($value, '-'));
        $dec = rtrim($dec, '0');
        $negative = str_starts_with($value, '-') && bccomp($value, '0', 3) !== 0;

        return ($negative ? '-' : '').strrev(implode('.', str_split(strrev($int), 3))).($dec === '' ? '' : ','.$dec);
    }
}
