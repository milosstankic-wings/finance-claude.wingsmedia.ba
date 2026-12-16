<?php

namespace Tests\Feature\Treasury;

use App\Domain\Treasury\DecisionQueue;
use App\Models\PaymentDecision;
use App\Models\PlanEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DecisionQueueTest extends TestCase
{
    use RefreshDatabase, TreasuryFixtures;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Carbon::parse('2026-12-16');
        $this->makeOrganization();
    }

    public function test_lista_danas_za_odluku_zatvara_manjak_po_prioritetu(): void
    {
        $km = $this->makeAccount('NLB KM', 'BAM', '20000.00', $this->today);
        $this->acceptedStatement($km, $this->today);
        $scenario = $this->makeScenario();
        $this->setReserve('10000.00');
        $partner = $this->partner('Vesna');
        $overdue = $this->planEvent('Faktura stara', '-4000.00', $this->today->copy()->subDays(3), ['status' => 'overdue', 'days_overdue' => 3, 'partner_id' => $partner->id]);
        $overdue->update(['expected_on' => $this->today->toDateString()]);
        $this->planEvent('Faktura danas', '-5000.00', $this->today, ['partner_id' => $partner->id]);
        $this->planEvent('Faktura za 2 dana', '-3000.00', $this->today->copy()->addDays(2));
        $this->planEvent('Faktura van horizonta', '-999.00', $this->today->copy()->addDays(100));

        $queue = app(DecisionQueue::class)->today($this->org, $scenario, $this->today);

        // Najniže raspoloživo 20.000 − 12.000 = 8.000, manjak ispod rezerve 2.000 → plativo 12.000 − 2.000 = 10.000.
        $this->assertSame('2000.0000', $queue['spend']->shortfallAmount);
        $this->assertSame('10000.0000', $queue['budget_bam']);
        $this->assertCount(3, $queue['items']);
        $this->assertSame('Faktura stara', $queue['items'][0]['title']);
        $this->assertSame(3, $queue['items'][0]['days_late']);
        $this->assertSame('Vesna', $queue['items'][0]['partner']);
        $this->assertStringContainsString('Kasni 3 dana', $queue['items'][0]['consequence']);
        $this->assertSame('pay', $queue['items'][0]['proposed_decision']);
        $this->assertSame('Faktura danas', $queue['items'][1]['title']);
        $this->assertSame('pay', $queue['items'][1]['proposed_decision']);
        $this->assertStringContainsString('danas', $queue['items'][1]['consequence']);
        $this->assertSame('partial', $queue['items'][2]['proposed_decision']);
        $this->assertSame('1000.0000', $queue['items'][2]['proposed_amount_bam']);
        // raspoloživo danas 11.000 (20.000 − 9.000 planirano danas); poslije djelimične uplate 1.000 → 10.000 = rezerva
        $this->assertSame('11000.0000', $queue['items'][1]['balance_after_bam']);
        $this->assertSame('10000.0000', $queue['items'][2]['balance_after_bam']);
    }

    public function test_bez_manjka_sve_je_plativo_a_veliki_odliv_dobija_djelimicno(): void
    {
        $km = $this->makeAccount('NLB KM', 'BAM', '50000.00', $this->today);
        $this->acceptedStatement($km, $this->today);
        $scenario = $this->makeScenario();
        $this->setReserve('10000.00');
        $this->planEvent('A', '-4000.00', $this->today);
        $this->planEvent('B', '-5000.00', $this->today);
        $this->planEvent('Velika', '-20000.00', $this->today->copy()->addDays(2));

        $queue = app(DecisionQueue::class)->today($this->org, $scenario, $this->today);
        // najniže 50.000 − 29.000 = 21.000 ≥ rezerva → sve pay
        $this->assertNull($queue['spend']->shortfallAmount);
        $this->assertSame('29000.0000', $queue['budget_bam']);
        $this->assertSame(['pay', 'pay', 'pay'], array_column($queue['items'], 'proposed_decision'));
        $this->assertSame('41000.0000', $queue['items'][1]['balance_after_bam']);

        PlanEvent::where('title', 'Velika')->update(['amount' => '-40000.00']);
        $queue = app(DecisionQueue::class)->today($this->org, $scenario, $this->today);
        // najniže 50.000 − 49.000 = 1.000 → manjak 9.000 → plativo 40.000: A pay, B pay, Velika djelimično 31.000
        $this->assertSame('9000.0000', $queue['spend']->shortfallAmount);
        $this->assertSame('40000.0000', $queue['budget_bam']);
        $this->assertSame(['pay', 'pay', 'partial'], array_column($queue['items'], 'proposed_decision'));
        $this->assertSame('31000.0000', $queue['items'][2]['proposed_amount_bam']);
        $this->assertSame('10000.0000', $queue['items'][2]['balance_after_bam']);
    }

    public function test_bez_potvrdjenog_stanja_sve_ceka(): void
    {
        $this->makeAccount('NLB KM', 'BAM', '50000.00', $this->today); // bez izvoda
        $scenario = $this->makeScenario();
        $this->planEvent('A', '-4000.00', $this->today);

        $queue = app(DecisionQueue::class)->today($this->org, $scenario, $this->today);

        $this->assertNull($queue['budget_bam']);
        $this->assertSame('hold', $queue['items'][0]['proposed_decision']);
        $this->assertStringContainsString('Nije moguće potvrditi', $queue['items'][0]['reason']);
    }

    public function test_odluka_samo_mijenja_plan(): void
    {
        $this->makeAccount('NLB KM', 'BAM', '50000.00', $this->today);
        $this->makeScenario();
        $user = User::create(['name' => 'Miloš', 'email' => 'm@test.local', 'password' => 'x', 'organization_id' => $this->org->id]);
        $event = $this->planEvent('Faktura', '-9000.00', $this->today);

        $queue = app(DecisionQueue::class);
        $queue->decide($event, 'postpone', $user->id, $this->today, null, $this->today->copy()->addDays(5), 'čeka priliv');
        $this->assertSame($this->today->copy()->addDays(5)->toDateString(), $event->fresh()->expected_on->toDateString());

        $queue->decide($event->fresh(), 'partial', $user->id, $this->today, '4000.00', $this->today->copy()->addDays(7));
        $events = PlanEvent::orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame('-5000.0000', $events[0]->amount);
        $this->assertSame($this->today->copy()->addDays(7)->toDateString(), $events[0]->expected_on->toDateString());
        $this->assertSame('-4000.0000', $events[1]->amount);
        $this->assertSame($this->today->toDateString(), $events[1]->expected_on->toDateString());

        $queue->decide($events[1], 'pay', $user->id, $this->today);
        $this->assertSame('confirmed', $events[1]->fresh()->certainty);
        $this->assertSame(3, PaymentDecision::count());
        $this->assertSame(0, \App\Models\Transaction::count(), 'odluka nikad ne pravi transakciju');
    }
}
