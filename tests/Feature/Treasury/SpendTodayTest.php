<?php

namespace Tests\Feature\Treasury;

use App\Domain\Treasury\SpendToday;
use App\Domain\Treasury\SpendTodayResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SpendTodayTest extends TestCase
{
    use RefreshDatabase, TreasuryFixtures;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Carbon::parse('2026-12-16');
        $this->makeOrganization();
    }

    /** Codex test 6: danas 40.000, sutra obaveza 25.000, za sedam dana priliv 50.000, rezerva 10.000 → 5.000 KM. */
    public function test_codex_primjer_daje_pet_hiljada(): void
    {
        $account = $this->makeAccount('NLB KM', 'BAM', '40000.00', $this->today);
        $this->acceptedStatement($account, $this->today);
        $scenario = $this->makeScenario();
        $this->planEvent('Obaveza dobavljaču', '-25000.00', $this->today->copy()->addDay());
        $this->planEvent('Uplata kupca', '50000.00', $this->today->copy()->addDays(7));
        $this->setReserve('10000.00');

        $result = app(SpendToday::class)->calculate($this->org, $scenario, $this->today);

        $this->assertSame(SpendTodayResult::OK, $result->confidence, implode(' | ', $result->missingInputs));
        $this->assertSame('5000.00', $result->maxAmountBam);
        $this->assertSame('15000.0000', $result->lowestBalance);
        $this->assertSame($this->today->copy()->addDay()->toDateString(), $result->lowestDate);
        $this->assertNull($result->shortfallFirstDate);
        $this->assertNotNull($result->verification);
        $this->assertNotEmpty($result->explanation);
    }

    public function test_rezerva_sezdeset_hiljada_daje_nulu_i_prikazuje_manjak_sa_datumom(): void
    {
        $account = $this->makeAccount('NLB KM', 'BAM', '40000.00', $this->today);
        $this->acceptedStatement($account, $this->today);
        $scenario = $this->makeScenario();
        $this->planEvent('Obaveza dobavljaču', '-25000.00', $this->today->copy()->addDay());
        $this->planEvent('Uplata kupca', '50000.00', $this->today->copy()->addDays(7));
        // rezerva je podrazumijevano 60.000 KM

        $result = app(SpendToday::class)->calculate($this->org, $scenario, $this->today);

        $this->assertSame(SpendTodayResult::OK, $result->confidence);
        $this->assertSame('0.00', $result->maxAmountBam);
        $this->assertSame('60000.00', $result->reserveBam);
        $this->assertSame($this->today->toDateString(), $result->shortfallFirstDate);
        $this->assertSame('45000.0000', $result->shortfallAmount);
        $this->assertNull($result->negativeFirstDate);
    }

    public function test_izvod_star_pet_dana_znaci_nije_moguce_potvrditi(): void
    {
        $account = $this->makeAccount('NLB KM', 'BAM', '40000.00', $this->today->copy()->subDays(5));
        $this->acceptedStatement($account, $this->today->copy()->subDays(5));
        $scenario = $this->makeScenario();
        $this->setReserve('10000.00');

        $result = app(SpendToday::class)->calculate($this->org, $scenario, $this->today);

        $this->assertSame(SpendTodayResult::CANNOT_CONFIRM, $result->confidence);
        $this->assertNull($result->maxAmountBam);
        $this->assertSame('30000.00', $result->provisionalAmountBam);
        $this->assertStringContainsString('stariji od', implode(' ', $result->missingInputs));
    }

    public function test_bez_ijednog_izvoda_nije_moguce_potvrditi(): void
    {
        $this->makeAccount('NLB KM', 'BAM', '40000.00', $this->today);
        $scenario = $this->makeScenario();

        $result = app(SpendToday::class)->calculate($this->org, $scenario, $this->today);

        $this->assertSame(SpendTodayResult::CANNOT_CONFIRM, $result->confidence);
        $this->assertStringContainsString('nema prihvaćen izvod', implode(' ', $result->missingInputs));
    }

    public function test_isplata_je_ogranicena_vlastitim_novcem_racuna_isplate(): void
    {
        // KM račun ima 5.000, EUR račun 20.000 EUR; konsolidovano ima prostora, ali KM račun ne smije u minus.
        $km = $this->makeAccount('NLB KM', 'BAM', '5000.00', $this->today);
        $eur = $this->makeAccount('NLB EUR', 'EUR', '20000.00', $this->today, ['type' => 'fx']);
        $this->acceptedStatement($km, $this->today);
        $this->acceptedStatement($eur, $this->today);
        $scenario = $this->makeScenario();
        $this->setReserve('10000.00');

        $result = app(SpendToday::class)->calculate($this->org, $scenario, $this->today);

        $this->assertSame(SpendTodayResult::OK, $result->confidence);
        $this->assertSame($km->id, $result->payoutAccountId);
        $this->assertSame('5000.00', $result->maxAmountBam);
    }

    public function test_dug_na_racunu_ne_moze_biti_potrosen(): void
    {
        // Codex test 5 u projekciji: knjižno nula, povlačenje 71.852,39 → vlastiti novac nula, granica 0, manjak od danas.
        $account = $this->makeAccount('NLB KM', 'BAM', '0.00', $this->today, ['overdraft_limit' => '100000.00']);
        $this->acceptedStatement($account, $this->today);
        \App\Models\CreditFacility::create([
            'organization_id' => $this->org->id, 'bank_id' => $this->bank->id, 'bank_account_id' => $account->id,
            'name' => 'Prekoračenje', 'type' => 'overdraft', 'currency' => 'BAM', 'limit_amount' => '100000.00',
            'drawn_amount' => '71852.39', 'as_of' => $this->today->toDateString(),
        ]);
        $scenario = $this->makeScenario();
        $this->setReserve('10000.00');

        $result = app(SpendToday::class)->calculate($this->org, $scenario, $this->today);

        $this->assertSame('0.00', $result->maxAmountBam);
        $this->assertSame('-71852.3900', $result->lowestBalance);
        $this->assertSame($this->today->toDateString(), $result->negativeFirstDate);
    }
}
