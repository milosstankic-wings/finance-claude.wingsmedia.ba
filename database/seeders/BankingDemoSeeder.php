<?php

namespace Database\Seeders;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\Dto\StatementLineDraft;
use App\Domain\Banking\StatementImportService;
use App\Domain\Banking\TransferMatcher;
use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\Statement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Sintetički izvodi za demo račune iz DemoSeeder-a: ~3 mjeseca prometa do jučer, tako da završno stanje posljednjeg
 * izvoda bude jednako opening_balance računa iz DemoSeeder-a. Prolazi kroz pravi uvoz (kontrole, prihvatanje,
 * uparivanje transfera). Deterministički (fiksni seed), pa je ponovno pokretanje idempotentno (duplikati se preskaču).
 * Nije uvezan u DatabaseSeeder: pokreće se sa `php artisan db:seed --class=BankingDemoSeeder`.
 */
class BankingDemoSeeder extends Seeder
{
    private const CUSTOMERS = [
        ['Apoteka Zdravlje d.o.o. Tuzla', 'BA39 1610 0000 0000 1001'],
        ['Farmacija Centar d.o.o. Sarajevo', 'BA39 1990 0000 0000 1002'],
        ['Apoteka Vita Banja Luka', 'BA39 5620 0000 0000 1003'],
        ['Medika Plus d.o.o. Mostar', 'BA39 1610 0000 0000 1004'],
        ['Apoteka Sana Brčko', 'BA39 1340 0000 0000 1005'],
        ['Pharma Nova d.o.o. Zenica', 'BA39 1540 0000 0000 1006'],
    ];

    private const SUPPLIERS = [
        ['Veledrogerija Alfa d.o.o.', 'BA39 1990 0000 0000 2001', 1800, 9500],
        ['Logistika Trans d.o.o.', 'BA39 1610 0000 0000 2002', 350, 1400],
        ['Elektroprivreda RS', 'BA39 5620 0000 0000 2003', 420, 980],
        ['Telekom Srpske a.d.', 'BA39 5620 0000 0000 2004', 180, 390],
        ['Print Studio d.o.o.', 'BA39 1340 0000 0000 2005', 250, 2200],
        ['Agencija Marketing Mix d.o.o.', 'BA39 1990 0000 0000 2006', 900, 3500],
    ];

    public function run(): void
    {
        $org = Organization::query()->where('name', 'Wings Media d.o.o. (demo)')->first() ?? Organization::query()->first();
        if ($org === null) {
            $this->command?->warn('Nema organizacije: prvo pokreni DemoSeeder.');

            return;
        }
        $accounts = BankAccount::where('organization_id', $org->id)->get()->keyBy('name');
        foreach (['NLB KM', 'ASA KM', 'NLB EUR', 'NLB USD'] as $name) {
            if (! $accounts->has($name)) {
                $this->command?->warn("Nema računa $name: prvo pokreni DemoSeeder.");

                return;
            }
        }
        if (Statement::whereIn('bank_account_id', $accounts->pluck('id'))->exists()) {
            $this->command?->info('Demo izvodi već postoje: preskačem (idempotentno).');

            return;
        }

        mt_srand(20261216);
        $end = CarbonImmutable::today()->subDay();
        $start = $end->subDays(91);

        $byAccount = ['NLB KM' => [], 'ASA KM' => [], 'NLB EUR' => [], 'NLB USD' => [], 'ASA EUR' => []];
        $invoiceNo = 101;
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $d = $day->toDateString();
            $dom = (int) $day->format('j');
            $weekday = $day->isWeekday();

            if ($weekday) {
                // uplate kupaca po fakturama (1–3 dnevno)
                $n = mt_rand(1, 3);
                for ($i = 0; $i < $n; $i++) {
                    [$name, $iban] = self::CUSTOMERS[mt_rand(0, count(self::CUSTOMERS) - 1)];
                    $amount = $this->amount(180, 6400);
                    $byAccount['NLB KM'][$d][] = $this->line($d, credit: $amount, name: $name, account: $iban, desc: sprintf('UPLATA PO RN 26 3000 %06d', $invoiceNo++));
                }
                // plaćanja dobavljačima (0–2 dnevno)
                $n = mt_rand(0, 2);
                for ($i = 0; $i < $n; $i++) {
                    [$name, $iban, $lo, $hi] = self::SUPPLIERS[mt_rand(0, count(self::SUPPLIERS) - 1)];
                    $byAccount['NLB KM'][$d][] = $this->line($d, debit: $this->amount($lo, $hi), name: $name, account: $iban, desc: 'Plaćanje po računu '.mt_rand(100, 999).'/26');
                }
            }
            if ($dom === 10 && $weekday || $dom === 11 && ! $weekday) {
                $byAccount['NLB KM'][$d][] = $this->line($d, debit: '14860.00', name: 'Zaposleni (zbirni nalog)', desc: 'Isplata plata za prethodni mjesec');
                $byAccount['NLB KM'][$d][] = $this->line($d, debit: '9210.55', name: 'Poreska uprava RS', desc: 'Porezi i doprinosi na plate');
            }
            if ($dom === 20) {
                $byAccount['NLB KM'][$d][] = $this->line($d, debit: $this->amount(4200, 7800), name: 'UIO BiH', desc: 'PDV po prijavi za prethodni mjesec');
            }
            if ($dom === 15) {
                // interni prenos na ASA KM za ratu kredita (obje strane) + rata (glavnica i kamata odvojeno) na ASA
                $byAccount['NLB KM'][$d][] = $this->line($d, debit: '6200.00', name: 'Wings Media d.o.o. (demo)', account: $accounts['ASA KM']->iban, desc: 'Prenos na vlastiti račun ASA');
                $byAccount['ASA KM'][$d][] = $this->line($d, credit: '6200.00', name: 'Wings Media d.o.o. (demo)', account: $accounts['NLB KM']->iban, desc: 'Prenos sredstava sa NLB');
                $byAccount['ASA KM'][$d][] = $this->line($d, debit: '5029.23', name: 'ASA Banka d.d.', desc: 'Otplata glavnice kredita po ugovoru 17/24');
                $byAccount['ASA KM'][$d][] = $this->line($d, debit: '1012.40', name: 'ASA Banka d.d.', desc: 'Kamata po kreditu 17/24');
            }
            if ($dom === 5) {
                $byAccount['ASA KM'][$d][] = $this->line($d, debit: '1750.00', name: 'Nekretnine Brčko d.o.o.', desc: 'Zakup poslovnog prostora');
            }
            if ($day->isLastOfMonth()) {
                $byAccount['NLB KM'][$d][] = $this->line($d, debit: '48.50', name: 'NLB Banka a.d.', desc: 'Naknada za vođenje računa i platni promet');
                $byAccount['ASA KM'][$d][] = $this->line($d, debit: '22.00', name: 'ASA Banka d.d.', desc: 'Naknada za održavanje računa');
                $byAccount['NLB USD'][$d][] = $this->line($d, debit: '0.00', credit: '0.00', name: null, desc: 'Obracun kursnih razlika', raw: ['debit_bam' => mt_rand(0, 1) ? '0.04' : '0.00', 'credit_bam' => '0.00']);
            }
            if ($dom === 8 && $day->month % 2 === 0) {
                // kupovina deviza i plaćanje ino dobavljaču iz EUR
                $eur = (string) mt_rand(2000, 6000);
                $km = bcmul($eur, '1.95583', 2);
                $byAccount['NLB KM'][$d][] = $this->line($d, debit: $km, name: 'NLB Banka a.d.', desc: "Kupovina deviza $eur,00 EUR");
                $byAccount['NLB KM'][$d][] = $this->line($d, debit: '15.00', name: 'NLB Banka a.d.', desc: 'Naknada za konverziju');
                $byAccount['NLB EUR'][$d][] = $this->line($d, credit: $eur.'.00', name: 'Wings Media d.o.o. (demo)', desc: 'Konverzija iz KM', raw: ['debit_bam' => '0.00', 'credit_bam' => $km]);
                $payDay = $day->addDay()->gt($end) ? $d : $day->addDay()->toDateString();
                $byAccount['NLB EUR'][$payDay][] =
                    $this->line($payDay, debit: $eur.'.00', name: 'Pharma Import GmbH', desc: 'Plaćanje po predračunu PI-'.mt_rand(1000, 9999), raw: ['debit_bam' => $km, 'credit_bam' => '0.00']);
            }
            if ($dom === 28 && $day->month % 3 === 0) {
                $byAccount['NLB KM'][$d][] = $this->line($d, debit: '5000.00', name: 'Miloš Stankić (demo)', desc: 'Isplata dobiti vlasniku');
            }
            if ($dom === 3 && $day->month % 2 === 1) {
                $byAccount['NLB USD'][$d][] = $this->line($d, debit: '3.50', name: 'NLB Banka a.d.', desc: 'Naplata troškova ino banke po nalogu', raw: ['debit_bam' => '5.90', 'credit_bam' => '0.00']);
            }
        }

        // Posljednji dan: svaki račun dobija izvod (naknada ili nula), da plan ima svjež saldo na svim računima.
        $last = $end->toDateString();
        $byAccount['NLB EUR'][$last][] = $this->line($last, debit: '1.50', name: 'NLB Banka a.d.', desc: 'Naknada za vođenje deviznog računa', raw: ['debit_bam' => '2.93', 'credit_bam' => '0.00']);
        $byAccount['NLB USD'][$last][] = $this->line($last, debit: '0.00', credit: '0.00', desc: 'Obracun kursnih razlika', raw: ['debit_bam' => '0.00', 'credit_bam' => '0.01']);
        if ($accounts->has('ASA EUR')) {
            $byAccount['ASA EUR'][$last][] = $this->line($last, debit: '1.00', name: 'ASA Banka d.d.', desc: 'Naknada za održavanje deviznog računa', raw: ['debit_bam' => '1.96', 'credit_bam' => '0.00']);
        } else {
            unset($byAccount['ASA EUR']);
        }
        // Demo kurs USD (CBBH-stil) za posljednjih 100 dana, da konsolidacija ima protivvrijednost.
        for ($i = 0; $i <= 100; $i++) {
            \App\Models\FxRate::firstOrCreate(['currency' => 'USD', 'rate_date' => $end->subDays($i)->toDateString(), 'source' => 'demo'], ['rate_to_bam' => '1.68'.str_pad((string) (40 + ($i % 7)), 2, '0', STR_PAD_LEFT)]);
        }

        $service = StatementImportService::make();
        $summary = ['accepted' => 0, 'needs_review' => 0, 'duplicate' => 0];
        foreach ($byAccount as $name => $days) {
            ksort($days);
            $account = $accounts[$name];
            // Unazad: završno stanje posljednjeg izvoda = opening_balance računa iz DemoSeeder-a
            $net = '0';
            foreach ($days as $lines) {
                foreach ($lines as $l) {
                    $net = bcadd($net, bcsub($l->credit, $l->debit, 4), 4);
                }
            }
            $balance = bcsub($account->opening_balance ?? '0', $net, 4);
            $number = 0;
            $year = null;
            foreach ($days as $date => $lines) {
                $y = (int) substr($date, 0, 4);
                if ($y !== $year) {
                    $year = $y;
                    $number = 0;
                }
                $number++;
                $debit = '0';
                $credit = '0';
                foreach ($lines as $l) {
                    $debit = bcadd($debit, $l->debit, 4);
                    $credit = bcadd($credit, $l->credit, 4);
                }
                $closing = bcsub(bcadd($balance, $credit, 4), $debit, 4);
                $draft = new StatementDraft(
                    bankCode: $account->bank->code, accountNumber: $account->account_number, iban: $account->iban, currency: $account->currency,
                    statementNumber: (string) $number, statementDate: $date, openingBalance: $balance, closingBalance: $closing,
                    totalDebit: $debit, totalCredit: $credit, lines: $lines, parser: 'demo_seed',
                );
                $statement = $service->stage($draft, $account, null, null, 'upload');
                $summary[$statement->import_outcome ?? 'accepted']++;
                $balance = $closing;
            }
        }
        $matched = (new TransferMatcher())->match($org->id);
        $this->command?->info(sprintf('Demo izvodi: prihvaćeno %d, na provjeru %d, duplikata %d; upareno prenosa %d, konverzija %d.',
            $summary['accepted'], $summary['needs_review'], $summary['duplicate'], $matched['internal_transfers'], $matched['fx_conversions']));
    }

    private function line(string $date, string $debit = '0.00', string $credit = '0.00', ?string $name = null, ?string $account = null, ?string $desc = null, array $raw = []): StatementLineDraft
    {
        static $ref = 700100000;
        $ref++;

        return new StatementLineDraft(
            bookingDate: $date, valueDate: $date, bankReference: (string) $ref, counterpartyName: $name, counterpartyAccount: $account,
            description: $desc, debit: bcadd($debit, '0', 4), credit: bcadd($credit, '0', 4), raw: $raw,
        );
    }

    private function amount(int $lo, int $hi): string
    {
        return bcdiv((string) mt_rand($lo * 100, $hi * 100), '100', 2);
    }
}
