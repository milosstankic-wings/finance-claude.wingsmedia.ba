<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Današnji datum u Sarajevu, predstavljen kao ponoć u vremenskoj zoni aplikacije, isto kao datumi iz baze.
 * Ponoć u zoni Sarajeva je sat ili dva ranije od datuma iz baze, pa bi kašnjenje od jednog dana ispalo nula dana.
 */
final class LocalDay
{
    public static function today(): Carbon
    {
        return Carbon::parse(Carbon::now(config('treasury.timezone', 'Europe/Sarajevo'))->toDateString());
    }
}
