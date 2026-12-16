<?php

namespace Tests\Feature\Invoices;

use App\Domain\Access\Permissions;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesSeeder;

/** Pomoćne metode za testove faktura: organizacija, korisnici po ulogama, partner, račun i transakcija. */
trait InvoiceTestHelpers
{
    protected Organization $org;

    protected User $ena;

    protected User $milos;

    protected User $knjigovodja;

    protected User $marko;

    protected User $marketing;

    protected Partner $supplier;

    protected BankAccount $account;

    protected function setUpInvoiceWorld(): void
    {
        $this->seed(RolesSeeder::class);
        $this->org = Organization::create(['name' => 'Wings Media test', 'tax_id' => '4600000000000', 'is_default' => true]);
        $this->ena = $this->user('ena@test.local', Permissions::ROLE_ADMINISTRACIJA);
        $this->milos = $this->user('milos@test.local', Permissions::ROLE_DIREKTOR);
        $this->knjigovodja = $this->user('knjig@test.local', Permissions::ROLE_KNJIGOVODJA);
        $this->marko = $this->user('marko@test.local', Permissions::ROLE_VELEPRODAJA);
        $this->marketing = $this->user('marketing@test.local', Permissions::ROLE_MARKETING);
        $this->supplier = $this->partner('Vesna test', 'SI99999999', 'EUR');
        $bank = Bank::create(['code' => 'nlb', 'name' => 'NLB test']);
        $this->account = BankAccount::create([
            'organization_id' => $this->org->id, 'bank_id' => $bank->id, 'name' => 'NLB EUR', 'account_number' => '1', 'currency' => 'EUR',
        ]);
    }

    protected function user(string $email, string $role): User
    {
        $u = User::create(['name' => $email, 'email' => $email, 'password' => 'secret-test', 'organization_id' => $this->org->id]);
        $u->assignRole($role);

        return $u->fresh();
    }

    protected function partner(string $name, ?string $taxId, string $currency = 'BAM', array $extra = []): Partner
    {
        return Partner::create(array_merge([
            'organization_id' => $this->org->id, 'name' => $name, 'normalized_name' => strtolower($name), 'tax_id' => $taxId,
            'default_currency' => $currency, 'is_supplier' => true,
        ], $extra));
    }

    /** Transakcija po izvodu: negativan iznos je odliv. */
    protected function transaction(string $amount, string $currency = 'EUR', array $extra = []): Transaction
    {
        return Transaction::create(array_merge([
            'organization_id' => $this->org->id, 'bank_account_id' => $this->account->id, 'booked_on' => now()->toDateString(),
            'amount' => $amount, 'currency' => $currency, 'description' => 'test',
        ], $extra));
    }

    protected function invoiceData(array $overrides = []): array
    {
        return array_merge([
            'organization_id' => $this->org->id, 'partner_id' => $this->supplier->id, 'direction' => 'payable', 'type' => 'invoice',
            'number' => 'INV-1', 'currency' => 'EUR', 'gross_amount' => '1000.00', 'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
        ], $overrides);
    }
}
