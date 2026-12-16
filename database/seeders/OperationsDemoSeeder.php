<?php

namespace Database\Seeders;

use App\Domain\Courier\CourierService;
use App\Domain\Inventory\InventoryImport;
use App\Domain\Invoices\InvoiceNumber;
use App\Domain\Partners\PartnerService;
use App\Domain\Treasury\PlanEventSync;
use App\Models\Invoice;
use App\Models\ItemAlias;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/** Demo zaliha i kurira iz sintetičkih fajlova u database/seeders/data (isti sadržaj kao test fixture). Idempotentno: isti fajl se ne uvozi dvaput. */
class OperationsDemoSeeder extends Seeder
{
    public function run(): void
    {
        $org = Organization::query()->where('is_default', true)->first() ?? Organization::query()->first();
        $milos = User::where('email', 'milos@demo.local')->first();
        if (! $org || ! $milos) {
            return;
        }
        $data = database_path('seeders/data');

        // Zalihe: uvoz kretanja, pa potvrda mapiranja za dva artikla (treći ostaje u redu, da se vidi potvrda)
        $inventory = app(InventoryImport::class);
        $inventory->import($data.'/zalihe_komoran_demo.csv', $org, 'komoran', 'movements', $milos, 'zalihe_komoran_demo.csv');
        foreach (ItemAlias::where('organization_id', $org->id)->whereIn('external_code', ['BTS-001', 'VES-77'])->whereNull('item_id')->get() as $alias) {
            $inventory->confirmAlias($alias, null, $milos);
        }

        if (! config('courier.enabled')) {
            return;
        }
        // Kuriri: dvije izlazne fakture kupcima, izvoz pošiljki i jedan obračun
        $partners = app(PartnerService::class);
        $k1 = $partners->findOrCreate($org, ['name' => 'Kupac Jedan', 'is_customer' => true], $milos);
        $k2 = $partners->findOrCreate($org, ['name' => 'Kupac Dva', 'is_customer' => true], $milos);
        $invoice = function ($partner, string $number, string $gross, ?string $orderRef) use ($org) {
            return Invoice::firstOrCreate(
                ['organization_id' => $org->id, 'partner_id' => $partner->id, 'normalized_number' => InvoiceNumber::normalize($number), 'fiscal_year' => 2026, 'type' => 'invoice', 'version' => 1],
                ['direction' => 'receivable', 'number' => $number, 'issue_date' => '2026-11-30', 'due_date' => '2026-12-30', 'currency' => 'BAM', 'gross_amount' => $gross, 'status' => 'approved', 'order_reference' => $orderRef, 'lock_version' => 1],
            );
        };
        $invoice($k1, 'IF-2026-501', '117.00', null);
        $invoice($k2, 'IF-2026-502', '58.50', 'WEB-7781');
        $courier = app(CourierService::class);
        $courier->importShipments($data.'/xexpress_posiljke_demo.csv', $org, 'xexpress', $milos, 'xexpress_posiljke_demo.csv');
        $courier->importSettlement($data.'/xexpress_obracun_demo.csv', $org, 'xexpress', 'OBR-48', Carbon::parse('2026-12-10'), null, $milos, 'xexpress_obracun_demo.csv');
        app(PlanEventSync::class)->sync($org, Carbon::today('Europe/Sarajevo'));
    }
}
