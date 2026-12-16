<?php

namespace App\Console\Commands;

use App\Domain\Tax\TaxCalendar;
use App\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class TaxSync extends Command
{
    protected $signature = 'tax:sync';

    protected $description = 'Osvježava procjene poreskih obaveza (PDV, akontacije) i njihove događaje u planu.';

    public function handle(TaxCalendar $calendar): int
    {
        foreach (Organization::all() as $org) {
            $r = $calendar->refresh($org, Carbon::today('Europe/Sarajevo'));
            $this->info(sprintf('%s: %d obaveza (%d nepoznat iznos), plan +%d / ~%d', $org->name, $r['obligations'], $r['unknown'], $r['plan_created'], $r['plan_updated']));
        }

        return self::SUCCESS;
    }
}
