<?php

namespace Database\Seeders;

use App\Domain\Access\Permissions;
use App\Domain\Settings\Settings;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\CreditFacility;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\PartnerBankAccount;
use App\Models\Scenario;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Sintetički demo podaci. Imena korisnika su stvarne uloge iz codexa, svi podaci o partnerima, računima i iznosima su izmišljeni.
 * Brojevi računa i IBAN-i su namjerno nevažeći.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $org = Organization::firstOrCreate(
            ['name' => 'Wings Media d.o.o. (demo)'],
            ['short_name' => 'Wings', 'tax_id' => '4600000000000', 'vat_id' => '460000000000', 'address' => 'Semberska bb, Brčko', 'is_default' => true]
        );

        $users = [
            ['Miloš (direktor)', 'milos@demo.local', Permissions::ROLE_DIREKTOR, 'Direktor'],
            ['Ena (administracija)', 'ena@demo.local', Permissions::ROLE_ADMINISTRACIJA, 'Administracija'],
            ['Knjigovođa', 'knjigovodja@demo.local', Permissions::ROLE_KNJIGOVODJA, 'Knjigovodstvo'],
            ['Marko (veleprodaja)', 'marko@demo.local', Permissions::ROLE_VELEPRODAJA, 'Veleprodaja'],
            ['Nabavka i skladište', 'nabavka@demo.local', Permissions::ROLE_NABAVKA, 'Nabavka'],
            ['Marketing', 'marketing@demo.local', Permissions::ROLE_MARKETING, 'Marketing'],
            ['Tehnički administrator', 'tehnika@demo.local', Permissions::ROLE_TEHNICKI_ADMIN, 'IT'],
        ];
        foreach ($users as [$name, $email, $role, $title]) {
            $user = User::firstOrCreate(
                ['email' => $email],
                ['name' => $name, 'password' => Hash::make(env('DEMO_PASSWORD', 'demo-'.Str::random(12))), 'organization_id' => $org->id, 'job_title' => $title]
            );
            $user->syncRoles([$role]);
        }

        $nlb = Bank::firstOrCreate(['code' => 'nlb'], ['name' => 'NLB Banka a.d.', 'bic' => 'RAZBBA22XXX']);
        $asa = Bank::firstOrCreate(['code' => 'asa'], ['name' => 'ASA Banka d.d.', 'bic' => 'UNCRBA22XXX']);

        $accounts = [
            [$nlb, 'NLB KM', '56200000000001', 'BA39 5620 0000 0000 0001', 'BAM', 'current', '100000.00', '38500.00'],
            [$nlb, 'NLB EUR', '56200000000002', 'BA39 5620 0000 0000 0002', 'EUR', 'fx', '0', '4200.00'],
            [$nlb, 'NLB USD', '56200000000003', 'BA39 5620 0000 0000 0003', 'USD', 'fx', '0', '1.38'],
            [$asa, 'ASA KM', '13400000000001', 'BA39 1340 0000 0000 0001', 'BAM', 'current', '0', '12750.40'],
            [$asa, 'ASA EUR', '13400000000002', 'BA39 1340 0000 0000 0002', 'EUR', 'fx', '0', '950.00'],
        ];
        foreach ($accounts as [$bank, $name, $number, $iban, $cur, $type, $limit, $opening]) {
            BankAccount::firstOrCreate(
                ['bank_id' => $bank->id, 'account_number' => $number, 'currency' => $cur],
                ['organization_id' => $org->id, 'name' => $name, 'iban' => $iban, 'type' => $type, 'overdraft_limit' => $limit,
                    'opening_balance' => $opening, 'opening_balance_date' => now()->subDays(1)->toDateString()]
            );
        }

        CreditFacility::firstOrCreate(
            ['organization_id' => $org->id, 'name' => 'NLB dozvoljeno prekoračenje'],
            ['bank_id' => $nlb->id, 'bank_account_id' => BankAccount::where('name', 'NLB KM')->value('id'), 'type' => 'overdraft',
                'currency' => 'BAM', 'limit_amount' => '100000.00', 'drawn_amount' => '0.00', 'as_of' => now()->toDateString()]
        );
        CreditFacility::firstOrCreate(
            ['organization_id' => $org->id, 'name' => 'ASA dugoročni kredit (hala)'],
            ['bank_id' => $asa->id, 'type' => 'term_loan', 'currency' => 'BAM', 'limit_amount' => '300000.00',
                'drawn_amount' => '240000.00', 'interest_rate_pct' => '5.2', 'maturity_date' => now()->addYears(6)->toDateString(),
                'as_of' => now()->toDateString(), 'purpose' => 'hala']
        );

        foreach ([
            ['conservative', 'Konzervativni', ['naplata_kasni_dana' => 14, 'vjerovatne_obaveze' => 'uključene', 'procijenjeni_prilivi' => 'isključeni'], false],
            ['expected', 'Očekivani', ['naplata_kasni_dana' => 7, 'vjerovatne_obaveze' => 'uključene', 'procijenjeni_prilivi' => 'uključeni'], true],
            ['optimistic', 'Optimistični', ['naplata_kasni_dana' => 0, 'vjerovatne_obaveze' => 'isključene', 'procijenjeni_prilivi' => 'uključeni'], false],
        ] as [$code, $name, $assumptions, $default]) {
            Scenario::firstOrCreate(['organization_id' => $org->id, 'code' => $code], ['name' => $name, 'assumptions' => $assumptions, 'is_default' => $default]);
        }

        $partners = [
            ['Vesna d.o.o. (demo dobavljač)', 'SI', 'EUR', true, false, 'SI00000001', 'SI56 0000 0000 0000 001'],
            ['BTS Brčko (demo dobavljač)', 'BA', 'BAM', true, false, '4600000000001', 'BA39 1610 0000 0000 0011'],
            ['Take OFF Ltd (demo dobavljač)', 'GB', 'USD', true, false, null, 'GB00 TEST 0000 0000 0000 01'],
            ['Gradska apoteka (demo kupac)', 'BA', 'BAM', false, true, '4200000000002', null],
            ['Apoteka Zdravlje (demo kupac)', 'BA', 'BAM', false, true, '4200000000003', null],
            ['X Express (demo kurir)', 'BA', 'BAM', true, true, '4200000000004', null],
            ['Najam poslovnog prostora (demo)', 'BA', 'BAM', true, false, '4200000000005', null],
        ];
        foreach ($partners as [$name, $country, $cur, $supplier, $customer, $taxId, $iban]) {
            $p = Partner::firstOrCreate(
                ['organization_id' => $org->id, 'name' => $name],
                ['normalized_name' => Str::of($name)->ascii()->lower()->squish(), 'country' => $country, 'default_currency' => $cur,
                    'is_supplier' => $supplier, 'is_customer' => $customer, 'tax_id' => $taxId, 'payment_terms_days' => 30]
            );
            if ($iban) {
                PartnerBankAccount::firstOrCreate(['partner_id' => $p->id, 'iban' => $iban], ['currency' => $cur, 'status' => 'verified', 'verified_at' => now()]);
            }
        }

        $settings = app(Settings::class);
        $director = User::where('email', 'milos@demo.local')->first();
        foreach (Settings::DEFAULTS as $key => $value) {
            if ($value !== null) {
                $settings->set($key, $value, $org->id, $director?->id, 'Početna vrijednost (demo seed)');
            }
        }
    }
}
