<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\PlanEvent;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Ponavljajući plan događaji za demo (sintetički iznosi): plate, porezi, najam, rata kredita, pretplate, 3 mjeseca unaprijed.
 * Idempotentan: ključ je source_type „demo:<vrsta>“ + source_id = datum kao broj (Ymd).
 */
class TreasuryDemoSeeder extends Seeder
{
    public function run(): void
    {
        $org = Organization::query()->where('is_default', true)->first() ?? Organization::query()->first();
        if ($org === null) {
            return;
        }

        $costs = app(\App\Domain\Treasury\RecurringCosts::class);
        foreach ([
            ['payroll', 10, '18500.00', 'Plate i doprinosi', false], ['rent', 1, '2400.00', 'Najam poslovnog prostora', false], ['loan_principal', 15, '5150.00', 'Rata kredita ASA (hala)', false],
            ['subscription', 5, '380.00', 'Pretplate (softver, hosting)', false], ['marketing', 25, '3500.00', 'Meta/Google oglasi', true],
        ] as [$kind, $day, $amount, $name, $estimate]) {
            if (! \App\Models\RecurringCost::where('organization_id', $org->id)->where('kind', $kind)->where('name', $name)->exists()) {
                $first = Carbon::today()->day($day);
                $costs->create($org, ['kind' => $kind, 'name' => $name, 'currency' => 'BAM', 'interval_months' => 1, 'is_estimate' => $estimate, 'note' => 'Demo: sintetički iznos',
                    'first_due_on' => ($first->lt(Carbon::today()) ? $first->addMonthNoOverflow() : $first)->toDateString(), 'amount' => $amount], null);
            }
        }
        PlanEvent::where('organization_id', $org->id)->whereIn('source_type', ['demo:payroll', 'demo:rent', 'demo:loan_principal', 'demo:loan_interest', 'demo:subscription', 'demo:marketing'])
            ->whereIn('status', ['planned', 'overdue'])->update(['status' => 'cancelled', 'note' => 'Zamijenjeno fiksnim troškom']);

        $templates = [
            // vrsta, dan u mjesecu, iznos (negativno = odliv), naslov, certainty
            ['tax', 20, '-6200.00', 'PDV (procjena do potvrde knjigovođe)', 'estimated'],
            ['receivable', 12, '9800.00', 'Obračun kurira X Express (procjena priliva)', 'estimated'],
        ];

        $start = Carbon::today()->startOfMonth();
        for ($m = 0; $m < 3; $m++) {
            $month = $start->copy()->addMonths($m);
            foreach ($templates as [$kind, $day, $amount, $title, $certainty]) {
                $date = $month->copy()->day(min($day, $month->daysInMonth));
                if ($date->lt(Carbon::today())) {
                    continue;
                }
                PlanEvent::firstOrCreate(
                    ['organization_id' => $org->id, 'source_type' => 'demo:'.$kind, 'source_id' => (int) $date->format('Ymd')],
                    [
                        'scenario_id' => null,
                        'kind' => $kind,
                        'title' => $title,
                        'amount' => $amount,
                        'currency' => 'BAM',
                        'due_on' => $date->toDateString(),
                        'expected_on' => $date->toDateString(),
                        'certainty' => $certainty,
                        'is_probable' => false,
                        'status' => 'planned',
                        'note' => 'Demo: sintetički ponavljajući događaj',
                    ]
                );
            }
        }
    }
}
