<?php

namespace Tests\Feature\Treasury;

use App\Domain\Treasury\RecurringSuggestions;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\PlanEvent;
use App\Models\RecurringCost;
use App\Models\Scenario;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Prijedlozi fiksnih troškova iz izvoda: nude se, a u plan ulaze tek potvrdom. */
class RecurringSuggestionsTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        Carbon::setTestNow(Carbon::create(2026, 12, 16));
        Scenario::create(['organization_id' => $this->org->id, 'code' => 'expected', 'name' => 'Očekivani', 'assumptions' => [], 'is_default' => true]);
        $bank = Bank::firstOrCreate(['code' => 'nlb'], ['name' => 'NLB']);
        $this->bankAccount = BankAccount::create(['organization_id' => $this->org->id, 'bank_id' => $bank->id, 'name' => 'KM', 'account_number' => '1', 'currency' => 'BAM', 'type' => 'current', 'overdraft_limit' => '0']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function paid(string $date, string $amount, string $name, string $description, array $extra = []): void
    {
        Transaction::create($extra + ['organization_id' => $this->org->id, 'bank_account_id' => $this->bankAccount->id, 'booked_on' => $date, 'amount' => '-'.$amount, 'currency' => 'BAM', 'amount_bam' => '-'.$amount,
            'counterparty_name' => $name, 'description' => $description, 'source_type' => 'statement', 'kind' => 'external', 'flow_class' => 'operating', 'match_status' => 'unmatched']);
    }

    private function world(): void
    {
        foreach (['09' => ['700.00', '95.10'], '10' => ['700.00', '130.40'], '11' => ['700.00', '88.00']] as $m => [$rent, $power]) {
            $this->paid("2026-$m-05", $rent, $m === '10' ? 'ZAKUPODAVAC D.O.O. BRCKO' : 'Zakupodavac', "zakup $m/26", ['counterparty_account' => '1990000000000011']);
            $this->paid("2026-$m-18", $power, 'Komunalno', 'elektricna energija');
            $this->paid("2026-$m-20", (string) (((int) $m - 8) * 1000), 'Dobavljac robe', 'faktura');       // različiti iznosi
            $this->paid("2026-$m-10", '500.00', 'UIO BIH', 'uplata indirektnih poreza');             // porez
            $this->paid("2026-$m-03", '1500.00', 'Radnik', 'plata', ['kind' => 'payroll']);          // plata
        }
        $this->paid('2026-12-05', '700.00', 'Zakupodavac', 'zakup 12/26', ['counterparty_account' => '1990000000000011']);
        $this->paid('2026-10-11', '60.00', 'Jednom', 'zakup sale');
    }

    public function test_predlaze_samo_ono_sto_se_stvarno_ponavlja(): void
    {
        $this->world();
        $list = app(RecurringSuggestions::class)->list($this->org, Carbon::today());

        $this->assertSame(['Zakupodavac', 'Komunalno'], $list->pluck('name')->all());
        $this->assertSame(['rent', '700.0000', false, '2027-01-05'], [$list[0]['kind'], $list[0]['amount'], $list[0]['is_estimate'], $list[0]['first_due_on']]);
        $this->assertSame(['utilities', '95.1000', true, '2026-12-18'], [$list[1]['kind'], $list[1]['amount'], $list[1]['is_estimate'], $list[1]['first_due_on']]);
        $this->assertSame(0, RecurringCost::count() + PlanEvent::count(), 'prijedlog ne mijenja plan');
    }

    public function test_dva_sajta_kartica_bez_broja_racuna_su_dva_troska(): void
    {
        foreach (['09', '10', '11'] as $m) {
            $this->paid("2026-$m-16", '19.70', 'WWW.MAKE.COM', '10.59USD');
            $this->paid("2026-$m-22", '390.00', 'WWW.DRUGISAJT.COM', '199.00USD');
        }

        $this->assertSame(['WWW.DRUGISAJT.COM' => '390.0000', 'WWW.MAKE.COM' => '19.7000'], app(RecurringSuggestions::class)->list($this->org, Carbon::today())->pluck('amount', 'name')->all());
    }

    public function test_potvrda_unosi_trosak_a_odbijeni_se_ne_nudi_ponovo(): void
    {
        $this->world();
        [$rent, $power] = app(RecurringSuggestions::class)->list($this->org, Carbon::today())->all();
        $this->actingAs($this->milos)->get('/fiksni-troskovi')->assertOk()->assertSee('Prijedlozi s izvoda');
        $this->post('/fiksni-troskovi', ['name' => 'Najam', 'kind' => 'rent', 'amount' => '700,00', 'currency' => 'BAM', 'interval_months' => 1, 'first_due_on' => $rent['first_due_on'], 'suggestion_key' => $rent['key']])->assertSessionHasNoErrors();
        $this->post('/fiksni-troskovi/prijedlozi/odbaci', ['suggestion_key' => $power['key']])->assertSessionHasNoErrors();

        $this->assertSame('700.0000', RecurringCost::sole()->amounts()->sole()->amount);
        $this->get('/fiksni-troskovi')->assertOk()->assertDontSee('Prijedlozi s izvoda');
    }
}
