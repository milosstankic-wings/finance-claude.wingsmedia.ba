<?php

namespace Tests\Feature\Banking;

use App\Domain\Banking\CreditPosition;
use App\Models\CardReservation;
use App\Models\CreditFacility;

/** Codex test 5: limit 100.000, neiskorišćeno 28.147,61, knjižno nula → dug 71.852,39 KM, vlastiti novac nula. */
class CreditPositionTest extends BankingTestCase
{
    public function test_limit_nije_novac_i_dug_se_racuna_jednom(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '0.00', '11111111', limit: '100000.00');
        CreditFacility::create([
            'organization_id' => $this->org->id, 'bank_id' => $this->nlb->id, 'bank_account_id' => $acc->id,
            'name' => 'Prekoračenje', 'type' => 'overdraft', 'currency' => 'BAM',
            'limit_amount' => '100000.00', 'drawn_amount' => '71852.39', 'as_of' => '2026-03-01',
        ]);

        $pos = (new CreditPosition())->forAccount($acc, '2026-03-01');

        $this->assertSame('0.0000', $pos['book_balance']);
        $this->assertSame('0.0000', $pos['own_funds']);
        $this->assertSame('71852.3900', $pos['debt']);
        $this->assertSame('28147.6100', $pos['free_overdraft']);
        $this->assertSame('100000.0000', $pos['limit']);

        $debt = (new CreditPosition())->organizationDebt($this->org->id, '2026-03-01');
        $this->assertSame('71852.3900', $debt['total_debt_bam'], 'Dug se ne broji i kroz saldo i kroz povlačenje');
    }

    public function test_negativan_saldo_je_dug_a_pozitivan_vlastiti_novac(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '-15000.00', '11111111', limit: '100000.00');
        $this->importDraft($this->draft($acc, '1', '2026-02-02', '-15000.00', [['date' => '2026-02-02', 'credit' => '5000.00']]), $acc);

        $pos = (new CreditPosition())->forAccount($acc, '2026-02-02');
        $this->assertSame('-10000.0000', $pos['book_balance']);
        $this->assertSame('10000.0000', $pos['debt']);
        $this->assertSame('0.0000', $pos['own_funds']);
        $this->assertSame('90000.0000', $pos['free_overdraft']);
        $this->assertSame('statement', $pos['balance_source']);

        $this->importDraft($this->draft($acc, '2', '2026-02-03', '-10000.00', [['date' => '2026-02-03', 'credit' => '12000.00']]), $acc);
        $pos = (new CreditPosition())->forAccount($acc, '2026-02-03');
        $this->assertSame('2000.0000', $pos['own_funds']);
        $this->assertSame('0.0000', $pos['debt']);
    }

    public function test_rezervacija_kartice_se_oduzima_jednom_a_bez_podataka_nije_nula(): void
    {
        $acc = $this->account('NLB KM', 'BAM', '1000.00', '11111111');
        CardReservation::create(['bank_account_id' => $acc->id, 'reserved_on' => '2026-02-01', 'amount' => '200.00', 'currency' => 'BAM']);
        $pos = (new CreditPosition())->forAccount($acc, '2026-02-02');
        $this->assertSame('1000.0000', $pos['own_funds']);
        $this->assertSame('800.0000', $pos['available_own_funds']);

        $empty = $this->account('ASA EUR', 'EUR', null, '55555555', $this->asa);
        $pos = (new CreditPosition())->forAccount($empty, '2026-02-02');
        $this->assertNull($pos['book_balance']);
        $this->assertNull($pos['own_funds']);
        $this->assertSame('unavailable', $pos['balance_source']);
    }

    public function test_dugorocni_kredit_bez_racuna_ulazi_u_dug_organizacije(): void
    {
        $this->account('NLB KM', 'BAM', '5000.00', '11111111');
        CreditFacility::create([
            'organization_id' => $this->org->id, 'bank_id' => $this->asa->id, 'name' => 'Kredit hala', 'type' => 'term_loan',
            'currency' => 'EUR', 'limit_amount' => '150000.00', 'drawn_amount' => '100000.00',
        ]);

        $debt = (new CreditPosition())->organizationDebt($this->org->id, '2026-03-01');
        $this->assertSame('195583.0000', $debt['total_debt_bam']);
        $this->assertCount(1, $debt['items']);
    }
}
