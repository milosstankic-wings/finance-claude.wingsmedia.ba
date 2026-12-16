<?php

namespace Database\Seeders;

use App\Domain\Invoices\AllocationService;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\InvoiceType;
use App\Domain\Partners\PartnerService;
use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\PurchaseOrder;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Sintetičke fakture za demo. Zahtijeva RolesSeeder i DemoSeeder (korisnici i partneri). Svi iznosi i brojevi su izmišljeni.
 */
class InvoicesDemoSeeder extends Seeder
{
    public function run(): void
    {
        $org = Organization::where('is_default', true)->firstOrFail();
        if (\App\Models\Invoice::where('organization_id', $org->id)->where('number', 'PRO-2026-118')->exists()) {
            $this->command?->info('InvoicesDemoSeeder: demo fakture već postoje, preskačem.');

            return;
        }
        $ena = User::where('email', 'ena@demo.local')->firstOrFail();
        $milos = User::where('email', 'milos@demo.local')->firstOrFail();
        $knjigovodja = User::where('email', 'knjigovodja@demo.local')->firstOrFail();

        $invoices = app(InvoiceService::class);
        $allocations = app(AllocationService::class);
        $partners = app(PartnerService::class);

        $vesna = Partner::where('name', 'like', 'Vesna%')->firstOrFail();
        $bts = Partner::where('name', 'like', 'BTS%')->firstOrFail();
        $takeoff = Partner::where('name', 'like', 'Take OFF%')->firstOrFail();
        $najam = Partner::where('name', 'like', 'Najam%')->firstOrFail();
        $kurir = Partner::where('name', 'like', 'X Express%')->firstOrFail();
        $apoteka1 = Partner::where('name', 'like', 'Gradska apoteka%')->firstOrFail();
        $apoteka2 = Partner::where('name', 'like', 'Apoteka Zdravlje%')->firstOrFail();

        $base = fn (Partner $p, string $number, string $gross, string $currency, int $daysAgo, int $terms = 30, array $extra = []) => array_merge([
            'organization_id' => $org->id, 'partner_id' => $p->id, 'direction' => InvoiceType::DIRECTION_PAYABLE, 'type' => InvoiceType::INVOICE,
            'number' => $number, 'currency' => $currency, 'gross_amount' => $gross,
            'issue_date' => now()->subDays($daysAgo)->toDateString(), 'due_date' => now()->subDays($daysAgo)->addDays($terms)->toDateString(),
        ], $extra);

        // Vesna: predračun 40.000 EUR, avans 12.000, konačna 40.000 → otvoreno 28.000 (codex primjer, veći iznosi)
        $order = PurchaseOrder::firstOrCreate(['organization_id' => $org->id, 'partner_id' => $vesna->id, 'number' => 'PO-2026-011'],
            ['ordered_on' => now()->subDays(40)->toDateString(), 'expected_on' => now()->addDays(20)->toDateString(), 'currency' => 'EUR', 'total_amount' => '40000.00', 'brand' => 'Vesna']);
        $proforma = $invoices->create($base($vesna, 'PRO-2026-118', '40000.00', 'EUR', 40, 10, ['type' => InvoiceType::PROFORMA, 'order_reference' => 'PO-2026-011', 'brand' => 'Vesna', 'fx_rate' => '1.95583']), $ena);
        $proforma = $invoices->verify($proforma, $ena);
        $proforma = $invoices->submitForApproval($proforma, $ena);
        $proforma = $invoices->approve($proforma, $milos, 'Odobren avans 30 %');
        $eurAccount = BankAccount::where('currency', 'EUR')->orderBy('id')->first();
        if ($eurAccount) {
            $advanceTx = Transaction::create([
                'organization_id' => $org->id, 'bank_account_id' => $eurAccount->id, 'booked_on' => now()->subDays(35)->toDateString(),
                'value_date' => now()->subDays(35)->toDateString(), 'amount' => '-12000.00', 'currency' => 'EUR', 'fx_rate' => '1.95583',
                'amount_bam' => '-23469.96', 'counterparty_name' => $vesna->name, 'reference' => 'PRO-2026-118', 'description' => 'Avans 30 % po predračunu PRO-2026-118 (demo)',
                'kind' => 'external', 'flow_class' => 'operating', 'match_status' => 'matched', 'classified_by' => 'rule',
            ]);
            $allocations->allocatePayment($proforma, $advanceTx, '12000.00', $milos);
        }
        $final = $invoices->create($base($vesna, 'INV-2026-2041', '40000.00', 'EUR', 5, 30, ['type' => InvoiceType::FINAL, 'related_invoice_id' => $proforma->id, 'order_reference' => 'PO-2026-011', 'brand' => 'Vesna', 'fx_rate' => '1.95583',
            'net_amount' => '40000.00', 'tax_amount' => '0.00', 'lines' => [
                ['name' => 'Vesna model A, crna, 36–41', 'quantity' => '400', 'unit' => 'par', 'unit_price' => '55.00', 'amount' => '22000.00', 'brand' => 'Vesna', 'tax_rate' => '0'],
                ['name' => 'Vesna model B, bijela, 36–41', 'quantity' => '300', 'unit' => 'par', 'unit_price' => '60.00', 'amount' => '18000.00', 'brand' => 'Vesna', 'tax_rate' => '0'],
            ]]), $ena);
        $final = $invoices->verify($final, $ena);
        $final = $invoices->submitForApproval($final, $ena);
        $final = $invoices->approve($final, $milos);
        $allocations->applyRelatedAdvances($final, $milos); // 12.000 avansa primijenjeno, otvoreno 28.000 EUR
        app(\App\Domain\Invoices\OrderLinking::class)->linkInvoiceToOrder($final, $order);

        // BTS Brčko: nekoliko KM faktura u raznim statusima
        $bts1 = $invoices->create($base($bts, '26-3000-000412', '8430.50', 'BAM', 12, 30, ['brand' => 'BTS', 'net_amount' => '7206.41', 'tax_amount' => '1224.09', 'lines' => [
            ['name' => 'BTS dječija obuća, kolekcija jesen', 'quantity' => '120', 'unit' => 'par', 'unit_price' => '60.0534', 'amount' => '7206.41', 'brand' => 'BTS', 'tax_rate' => '17'],
        ]]), $ena);
        $bts1 = $invoices->verify($bts1, $ena);
        $bts1 = $invoices->submitForApproval($bts1, $ena);
        $bts1 = $invoices->approve($bts1, $milos);
        $bts2 = $invoices->create($base($bts, '26-3000-000455', '3120.00', 'BAM', 4, 30, ['brand' => 'BTS']), $ena);
        $bts2 = $invoices->verify($bts2, $ena);
        $bts2 = $invoices->submitForApproval($bts2, $ena);
        $bts3 = $invoices->create($base($bts, '26-3000-000470', '1980.00', 'BAM', 1, 30, ['brand' => 'BTS']), $ena);
        // mogući duplikat: isti iznos i datum, drugačiji broj
        $invoices->create($base($bts, '26-3000-000471', '1980.00', 'BAM', 1, 30, ['brand' => 'BTS']), $ena);
        // zbir stavki se ne slaže s ukupnim
        $invoices->create($base($bts, '26-3000-000480', '2500.00', 'BAM', 2, 30, ['brand' => 'BTS', 'tax_amount' => '340.00', 'lines' => [
            ['name' => 'BTS papuče', 'quantity' => '50', 'unit_price' => '40.00', 'amount' => '2000.00', 'brand' => 'BTS', 'tax_rate' => '17'],
        ]]), $ena);

        // Take OFF: USD faktura s više brendova na stavkama
        $to = $invoices->create($base($takeoff, 'TO/2026/0092', '12600.00', 'USD', 20, 60, ['fx_rate' => '1.80', 'net_amount' => '12600.00', 'tax_amount' => '0', 'lines' => [
            ['name' => 'Cherokee uniforme', 'quantity' => '200', 'unit_price' => '33.00', 'amount' => '6600.00', 'brand' => 'Cherokee', 'tax_rate' => '0'],
            ['name' => 'My Medical House klompe', 'quantity' => '150', 'unit_price' => '40.00', 'amount' => '6000.00', 'brand' => 'My Medical House', 'tax_rate' => '0'],
        ]]), $ena);
        $to = $invoices->verify($to, $ena);
        $to = $invoices->submitForApproval($to, $ena);
        $to = $invoices->approve($to, $milos);

        // Najam: ponavljajuća faktura, prethodni mjeseci plaćeni i usklađeni, tekući otvoren
        foreach ([3, 2, 1, 0] as $monthsAgo) {
            $n = $invoices->create($base($najam, 'NAJ-'.now()->subMonths($monthsAgo)->format('Y-m'), '2400.00', 'BAM', $monthsAgo * 30 + 1, 15), $ena);
            $n = $invoices->verify($n, $ena);
            $n = $invoices->submitForApproval($n, $ena);
            $n = $invoices->approve($n, $milos);
            if ($monthsAgo >= 1) {
                $cash = $allocations->cash($n, '2400.00', $knjigovodja, 'Demo: plaćeno po izvodu (raspodjela se veže u modulu Banke)');
                $n->refresh();
                if ($monthsAgo >= 2) {
                    $invoices->markReconciled($n, $knjigovodja, 'PAN-DEMO-'.$n->id);
                }
            }
        }

        // Kurir: obračun provizije, čeka odobrenje
        $k = $invoices->create($base($kurir, 'XE-2026-7781', '640.20', 'BAM', 3, 8), $ena);
        $k = $invoices->verify($k, $ena);
        $invoices->submitForApproval($k, $ena);

        // Odbijena i stornirana
        $r = $invoices->create($base($bts, '26-3000-000399', '150.00', 'BAM', 30, 30), $ena);
        $invoices->reject($r, $milos, 'Roba nije naručena');
        $c = $invoices->create($base($bts, '26-3000-000401', '999.00', 'BAM', 28, 30), $ena);
        $invoices->cancel($c, $milos, 'Pogrešan iznos, stiže ispravka', ['gross_amount' => '990.00']);

        // Izlazne fakture prema kupcima (naplata)
        $receivables = [
            [$apoteka1, '26-3000-000125', '405.54', 20], [$apoteka1, '26-3000-000280', '244.80', 15], [$apoteka1, '26-3000-000299', '917.89', 40],
            [$apoteka2, '26-3000-000301', '1250.00', 50], [$apoteka2, '26-3000-000333', '3400.00', 10], [$apoteka2, '26-3000-000340', '780.00', 2],
            [$apoteka1, '26-3000-000350', '2832.00', 35], [$apoteka2, '26-3000-000355', '629.00', 70], [$apoteka1, '26-3000-000360', '1120.00', 95], [$apoteka2, '26-3000-000361', '415.00', 1],
        ];
        foreach ($receivables as [$customer, $number, $gross, $daysAgo]) {
            $inv = $invoices->create($base($customer, $number, $gross, 'BAM', $daysAgo, 30, ['direction' => InvoiceType::DIRECTION_RECEIVABLE]), $ena);
            $inv = $invoices->verify($inv, $ena);
            $invoices->approve($invoices->submitForApproval($inv, $ena), $milos, 'Izlazna faktura: evidencija potraživanja');
        }

        // Partner s promjenom računa: novi račun neprovjeren, blokira odobrenje dok ga ne provjeri druga osoba
        $partners->registerBankAccount($bts, 'BA39 1610 0000 0000 0099', $ena, ['bank_name' => 'Nova banka (demo)', 'currency' => 'BAM']);
    }
}
