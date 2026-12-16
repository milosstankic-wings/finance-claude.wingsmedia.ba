<?php

namespace Tests\Feature\Access;

use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Prava aplikacija kreće prazna: jedna firma, jedan direktor, nijedan demo podatak. */
class AppSetupTest extends TestCase
{
    use RefreshDatabase;

    private function setupCommand(string $password = 'duga-lozinka-1', string $repeat = 'duga-lozinka-1')
    {
        return $this->artisan('app:setup')
            ->expectsQuestion('Naziv firme', 'Test d.o.o.')->expectsQuestion('JIB firme (13 cifara)', '4600000000000')
            ->expectsQuestion('Ime i prezime direktora', 'Test Direktor')->expectsQuestion('Mejl za prijavu', 'Direktor@test.ba')
            ->expectsQuestion('Lozinka (najmanje 12 znakova, ne vidi se dok kucaš)', $password)->expectsQuestion('Ponovi lozinku', $repeat);
    }

    public function test_setup_creates_empty_app_with_director_and_runs_only_once(): void
    {
        $this->setupCommand()->assertSuccessful();

        $user = User::sole();
        $this->assertTrue($user->hasRole('direktor') && Hash::check('duga-lozinka-1', $user->password) && $user->email === 'direktor@test.ba');
        $this->assertSame([1, 0, 0], [Organization::count(), Partner::count(), BankAccount::count()]);
        foreach (['/danas', '/plan', '/kontrole', '/banke', '/naplata', '/fiksni-troskovi', '/porezi', '/obaveze'] as $path) {
            $this->actingAs($user)->get($path)->assertOk();
        }

        $this->artisan('app:setup')->assertFailed();
    }

    public function test_wrong_repeat_writes_nothing(): void
    {
        $this->setupCommand(repeat: 'druga-lozinka-1')->assertFailed();
        $this->assertSame(0, User::count() + Organization::count());
    }

    public function test_bank_account_is_added_with_opening_balance(): void
    {
        $this->setupCommand()->assertSuccessful();
        $this->artisan('banking:add-account')->expectsQuestion('Banka', 'nlb')->expectsQuestion('Valuta', 'BAM')->expectsQuestion('Naziv računa', 'NLB KM')
            ->expectsQuestion('Broj računa', '562 000 1')->expectsQuestion('IBAN (prazno ako ga ne znaš)', '')->expectsQuestion('Dozvoljeni minus (0 ako ga nema)', '100.000,00')
            ->expectsQuestion('Stanje na kraju dana presjeka (prazno ako je nepoznato)', '1.234,56')->expectsQuestion('Datum presjeka (dd.mm.gggg)', '31.12.2026')->assertSuccessful();

        $account = BankAccount::sole();
        $this->assertSame(['5620001', '1234.5600', '100000.0000', '2026-12-31'], [$account->account_number, $account->opening_balance, $account->overdraft_limit, \Illuminate\Support\Carbon::parse($account->opening_balance_date)->toDateString()]);
    }

    public function test_setup_rejects_name_damaged_in_terminal(): void
    {
        $this->artisan('app:setup')
            ->expectsQuestion('Naziv firme', 'Test d.o.o.')->expectsQuestion('JIB firme (13 cifara)', '4600000000000')
            ->expectsQuestion('Ime i prezime direktora', "Test \xC4ć")->expectsQuestion('Mejl za prijavu', 'direktor@test.ba')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }
}
