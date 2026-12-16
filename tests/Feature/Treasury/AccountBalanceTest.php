<?php

namespace Tests\Feature\Treasury;

use App\Domain\Treasury\AccountBalance;
use App\Domain\Treasury\BalanceSnapshot;
use App\Models\CardReservation;
use App\Models\CreditFacility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AccountBalanceTest extends TestCase
{
    use RefreshDatabase, TreasuryFixtures;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Carbon::parse('2026-12-16');
        $this->makeOrganization();
    }

    /** Codex test 5: limit 100.000, neiskorišćeno 28.147,61, knjižno nula → dug 71.852,39 KM, vlastiti novac nula. */
    public function test_limit_nije_novac_i_dug_se_racuna_jednom(): void
    {
        $account = $this->makeAccount('NLB KM', 'BAM', '0.00', $this->today, ['overdraft_limit' => '100000.00']);
        $this->acceptedStatement($account, $this->today);
        CreditFacility::create([
            'organization_id' => $this->org->id, 'bank_id' => $this->bank->id, 'bank_account_id' => $account->id,
            'name' => 'Prekoračenje', 'type' => 'overdraft', 'currency' => 'BAM', 'limit_amount' => '100000.00',
            'drawn_amount' => '71852.39', 'as_of' => $this->today->toDateString(),
        ]);

        $snap = app(AccountBalance::class)->snapshot($account, $this->today);

        $this->assertSame('0.0000', $snap->ownFunds);
        $this->assertSame('71852.3900', $snap->overdraftUsed);
        $this->assertSame('28147.6100', $snap->overdraftFree);
        $this->assertSame('-71852.3900', $snap->netPosition);
        $this->assertSame(BalanceSnapshot::CONFIDENCE_OK, $snap->confidence);
    }

    public function test_negativan_saldo_i_povlacenje_se_ne_sabiraju(): void
    {
        $account = $this->makeAccount('NLB KM', 'BAM', '-71852.39', $this->today, ['overdraft_limit' => '100000.00']);
        CreditFacility::create([
            'organization_id' => $this->org->id, 'bank_id' => $this->bank->id, 'bank_account_id' => $account->id,
            'name' => 'Prekoračenje', 'type' => 'overdraft', 'currency' => 'BAM', 'limit_amount' => '100000.00',
            'drawn_amount' => '71852.39', 'as_of' => $this->today->toDateString(),
        ]);

        $snap = app(AccountBalance::class)->snapshot($account, $this->today);

        $this->assertSame('71852.3900', $snap->overdraftUsed);
        $this->assertSame('-71852.3900', $snap->netPosition);
        $this->assertSame('0.0000', $snap->ownFunds);
    }

    public function test_saldo_je_pocetno_plus_transakcije_poslije_pocetnog_datuma(): void
    {
        $opening = $this->today->copy()->subDays(3);
        $account = $this->makeAccount('NLB KM', 'BAM', '10000.00', $opening);
        $this->transaction($account, $opening, '-999.00'); // na dan početnog stanja: već uključeno u početno, ne broji se
        $this->transaction($account, $opening->copy()->addDay(), '2500.00');
        $this->transaction($account, $opening->copy()->addDays(2), '-1200.50');
        $this->transaction($account, $this->today->copy()->addDay(), '5000.00'); // budućnost: ne broji se

        $balance = app(AccountBalance::class);

        $this->assertSame('11299.5000', $balance->bookBalance($account, $this->today));
        $this->assertSame('12500.0000', $balance->bookBalance($account, $opening->copy()->addDay()));
        $this->assertNull($balance->bookBalance($account, $opening->copy()->subDay()));
    }

    public function test_rezervacija_kartice_se_ne_oduzima_dvaput(): void
    {
        $account = $this->makeAccount('NLB KM', 'BAM', '1000.00', $this->today->copy()->subDay());
        $settled = $this->transaction($account, $this->today, '-200.00');
        CardReservation::create(['bank_account_id' => $account->id, 'reserved_on' => $this->today->toDateString(), 'amount' => '200.00', 'currency' => 'BAM', 'settled_transaction_id' => $settled->id]);
        CardReservation::create(['bank_account_id' => $account->id, 'reserved_on' => $this->today->toDateString(), 'amount' => '50.00', 'currency' => 'BAM']);

        $snap = app(AccountBalance::class)->snapshot($account, $this->today);

        $this->assertSame('800.0000', $snap->bookBalance);
        $this->assertSame('50.0000', $snap->reservations);
        $this->assertSame('750.0000', $snap->netPosition);
    }

    public function test_pouzdanost_izvoda(): void
    {
        $account = $this->makeAccount('NLB KM', 'BAM', '100.00', $this->today->copy()->subDays(10));
        $balance = app(AccountBalance::class);

        $this->assertSame(BalanceSnapshot::CONFIDENCE_MISSING, $balance->snapshot($account, $this->today)->confidence);

        $this->acceptedStatement($account, $this->today->copy()->subDays(5), '1');
        $this->assertSame(BalanceSnapshot::CONFIDENCE_STALE, $balance->snapshot($account, $this->today)->confidence);
        $this->assertSame($this->today->copy()->subDays(5)->toDateString(), $balance->lastStatementDate($account));

        $this->acceptedStatement($account, $this->today->copy()->subDays(2), '2');
        $this->assertSame(BalanceSnapshot::CONFIDENCE_OK, $balance->snapshot($account, $this->today)->confidence);

        $noOpening = $this->makeAccount('Bez početnog', 'BAM', '0', $this->today);
        $noOpening->update(['opening_balance' => null]);
        $this->assertSame(BalanceSnapshot::CONFIDENCE_MISSING, $balance->snapshot($noOpening->fresh(), $this->today)->confidence);
        $this->assertNull($balance->snapshot($noOpening->fresh(), $this->today)->bookBalance);
    }
}
