<?php

namespace Tests\Feature\Treasury;

use App\Domain\Settings\Settings;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\PlanEvent;
use App\Models\Scenario;
use App\Models\Statement;
use App\Models\Transaction;
use Illuminate\Support\Carbon;

/**
 * Zajednički sintetički podaci za testove Treasury modula. Ne oslanja se na servise drugih grana.
 */
trait TreasuryFixtures
{
    protected Organization $org;

    protected Bank $bank;

    protected function makeOrganization(): Organization
    {
        $this->org = Organization::create(['name' => 'Test d.o.o.', 'is_default' => true]);
        $this->bank = Bank::create(['code' => 'nlb', 'name' => 'NLB Banka a.d.']);

        return $this->org;
    }

    protected function makeAccount(string $name, string $currency, string $opening, Carbon $openingDate, array $extra = []): BankAccount
    {
        return BankAccount::create(array_merge([
            'organization_id' => $this->org->id,
            'bank_id' => $this->bank->id,
            'name' => $name,
            'account_number' => 'ACC-'.strtoupper($name).'-'.$currency,
            'currency' => $currency,
            'type' => 'current',
            'overdraft_limit' => '0',
            'opening_balance' => $opening,
            'opening_balance_date' => $openingDate->toDateString(),
            'is_active' => true,
        ], $extra));
    }

    protected function acceptedStatement(BankAccount $account, Carbon $date, string $number = '1'): Statement
    {
        return Statement::create([
            'bank_account_id' => $account->id,
            'statement_number' => $number,
            'fiscal_year' => (int) $date->format('Y'),
            'statement_date' => $date->toDateString(),
            'status' => 'accepted',
            'accepted_at' => $date,
        ]);
    }

    protected function makeScenario(string $code = 'expected', array $assumptions = [], bool $default = true): Scenario
    {
        return Scenario::create([
            'organization_id' => $this->org->id,
            'code' => $code,
            'name' => ucfirst($code),
            'assumptions' => $assumptions,
            'is_default' => $default,
        ]);
    }

    protected function planEvent(string $title, string $amount, Carbon $expectedOn, array $extra = []): PlanEvent
    {
        return PlanEvent::create(array_merge([
            'organization_id' => $this->org->id,
            'kind' => bccomp($amount, '0', 4) < 0 ? 'payable' : 'receivable',
            'title' => $title,
            'amount' => $amount,
            'currency' => 'BAM',
            'due_on' => $expectedOn->toDateString(),
            'expected_on' => $expectedOn->toDateString(),
            'certainty' => 'confirmed',
            'status' => 'planned',
        ], $extra));
    }

    protected function transaction(BankAccount $account, Carbon $bookedOn, string $amount, array $extra = []): Transaction
    {
        return Transaction::create(array_merge([
            'organization_id' => $this->org->id,
            'bank_account_id' => $account->id,
            'booked_on' => $bookedOn->toDateString(),
            'value_date' => $bookedOn->toDateString(),
            'amount' => $amount,
            'currency' => $account->currency,
            'kind' => 'external',
            'flow_class' => 'operating',
        ], $extra));
    }

    protected function partner(string $name = 'Dobavljač d.o.o.'): Partner
    {
        return Partner::create([
            'organization_id' => $this->org->id,
            'name' => $name,
            'normalized_name' => strtolower($name),
            'is_supplier' => true,
        ]);
    }

    protected function invoice(Partner $partner, string $number, string $gross, ?Carbon $due, string $status = 'approved', array $extra = []): Invoice
    {
        return Invoice::create(array_merge([
            'organization_id' => $this->org->id,
            'partner_id' => $partner->id,
            'direction' => 'payable',
            'type' => 'invoice',
            'number' => $number,
            'normalized_number' => strtolower($number),
            'fiscal_year' => 2026,
            'issue_date' => ($due ?? Carbon::parse('2026-12-01'))->copy()->subDays(30)->toDateString(),
            'due_date' => $due?->toDateString(),
            'currency' => 'BAM',
            'gross_amount' => $gross,
            'status' => $status,
        ], $extra));
    }

    protected function setReserve(string $amount): void
    {
        app(Settings::class)->set(Settings::RESERVE_BAM, $amount, $this->org->id, null, 'test');
    }
}
