<?php

namespace Tests\Feature\Treasury;

use App\Domain\Banking\TransactionClassifier;
use App\Domain\Controls\ControlsService;
use App\Domain\Money\Money;
use App\Domain\Treasury\DecisionQueue;
use App\Domain\Treasury\PlanEventSync;
use App\Models\PlanEvent;
use App\Models\Scenario;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Plate i zbirni doprinosi: prepoznaju se s izvoda, naredni mjeseci su procjena, plaćeno se ne broji dvaput. */
class PayrollFromStatementsTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        $this->today = Carbon::create(2026, 12, 16);
        Carbon::setTestNow($this->today);
        Scenario::create(['organization_id' => $this->org->id, 'code' => 'expected', 'name' => 'Očekivani', 'assumptions' => [], 'is_default' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function booked(string $date, string $amount, string $description, array $extra = []): Transaction
    {
        $t = $this->transaction($amount, 'BAM', ['booked_on' => $date, 'description' => $description] + $extra);
        app(TransactionClassifier::class)->apply($t)->save();

        return $t;
    }

    private function sync(): void
    {
        app(PlanEventSync::class)->sync($this->org, Carbon::today());
    }

    /** @return array<int, string> mjesec => otvoreni iznos */
    private function open(string $part): array
    {
        return PlanEvent::where('source_type', 'statement:'.$part)->whereIn('status', ['planned', 'overdue'])->get()
            ->groupBy('source_id')->map(fn ($g) => Money::add(...$g->pluck('amount')->all()))->sortKeys()->all();
    }

    public function test_classifier_recognises_payroll_words_but_not_ordinary_payments(): void
    {
        $kind = fn (string $desc, string $amount = '-100.00', ?string $name = null) => app(TransactionClassifier::class)->classify(new Transaction(['amount' => $amount, 'description' => $desc, 'counterparty_name' => $name]))['kind'];
        $this->assertSame('payroll', $kind('Isplata plata za 11/2026'));
        $this->assertSame('payroll', $kind('PLAĆA NOVEMBAR'));
        $this->assertSame('payroll', $kind('Naknada za topli obrok'));
        $this->assertSame('payroll_contrib', $kind('Porezi i doprinosi na plate'));
        $this->assertSame('payroll_contrib', $kind('Porez na dohodak 11/26'));
        $this->assertSame('external', $kind('Uplata po računu 100'));
        $this->assertSame('external', $kind('Isplata dobavljaču po fakturi'));
        $this->assertSame('external', $kind('Invoice 12', '-100.00', 'Office Place Ltd'));
        $this->assertSame('fee', $kind('Provizija za isplatu plata'));
        $this->assertSame('external', $kind('Povrat plate', '100.00'), 'priliv se ne smatra platom bez ručne potvrde');
    }

    public function test_next_months_are_estimated_from_last_complete_month(): void
    {
        $this->booked('2026-10-10', '-9000.00', 'Isplata plata');
        $this->booked('2026-11-10', '-6000.00', 'Isplata plata');
        $this->booked('2026-11-12', '-4000.00', 'Plata radnika');
        $this->booked('2026-11-12', '-7000.00', 'Porezi i doprinosi na plate');
        $this->booked('2026-12-10', '-10000.00', 'Isplata plata');
        $this->sync();
        $this->sync();
        $net = $this->open('payroll');
        $this->assertArrayNotHasKey(202612, $net, 'decembarska plata je već na izvodu');
        $this->assertSame('-10000.0000', $net[202701]);
        $this->assertCount(18, $net);
        $contrib = $this->open('payroll_contrib');
        $this->assertSame('-7000.0000', $contrib[202612], 'doprinosi za decembar nisu plaćeni');
        $event = PlanEvent::where('source_type', 'statement:payroll_contrib')->where('source_id', 202612)->sole();
        $this->assertSame(['overdue', 4, '2026-12-16', 'estimated', 'payroll'], [$event->status, $event->days_overdue, $event->expected_on->toDateString(), $event->certainty, $event->kind]);
    }

    public function test_partial_payment_in_current_month_reduces_only_that_month(): void
    {
        $this->booked('2026-11-20', '-10000.00', 'Isplata plata');
        $this->booked('2026-12-15', '-4000.00', 'Isplata plata');
        $this->sync();
        $net = $this->open('payroll');
        $this->assertSame('-6000.0000', $net[202612]);
        $this->assertSame('-10000.0000', $net[202701]);
    }

    public function test_month_without_payment_stays_due_and_late_payment_closes_it_first(): void
    {
        $this->booked('2026-10-31', '-10000.00', 'Isplata plata');
        $this->sync();
        $this->assertSame(['-10000.0000', '-10000.0000'], array_slice(array_values($this->open('payroll')), 0, 2));
        $this->booked('2026-12-02', '-10000.00', 'Isplata plata');
        $this->sync();
        $net = $this->open('payroll');
        $this->assertArrayNotHasKey(202611, $net);
        $this->assertSame('-10000.0000', $net[202612]);
    }

    public function test_partial_decision_keeps_total_equal_to_what_remains(): void
    {
        $this->booked('2026-11-20', '-10000.00', 'Isplata plata');
        $this->sync();
        $event = PlanEvent::where('source_type', 'statement:payroll')->where('source_id', 202612)->sole();
        app(DecisionQueue::class)->decide($event, 'partial', $this->milos->id, $this->today, '4000.00', Carbon::parse('2026-12-28'));
        $this->sync();
        $this->assertSame('-10000.0000', $this->open('payroll')[202612]);
        $this->booked('2026-12-16', '-4000.00', 'Isplata plata');
        $this->sync();
        $this->assertSame('-6000.0000', $this->open('payroll')[202612]);
    }

    public function test_user_can_mark_a_transaction_and_rules_do_not_override_it(): void
    {
        $t = $this->booked('2026-11-10', '-3000.00', 'Nalog 55');
        $this->assertSame('external', $t->kind);
        $this->actingAs($this->marko)->post("/banke/transakcija/{$t->id}/vrsta", ['kind' => 'payroll'])->assertForbidden();
        $this->actingAs($this->ena)->post("/banke/transakcija/{$t->id}/vrsta", ['kind' => 'payroll'])->assertSessionHas('status');
        $this->assertSame(['payroll', 'user'], [$t->fresh()->kind, $t->fresh()->classified_by]);
        $this->artisan('banking:reclassify')->assertSuccessful();
        $this->assertSame('payroll', $t->fresh()->kind);
        $this->sync();
        $this->assertSame('-3000.0000', $this->open('payroll')[202701]);

        $linked = $this->booked('2026-11-10', '-10.00', 'Nalog 56', ['match_status' => 'matched']);
        $this->actingAs($this->ena)->post("/banke/transakcija/{$linked->id}/vrsta", ['kind' => 'payroll'])->assertSessionHas('error');
    }

    public function test_reclassify_applies_new_rules_to_old_unmatched_transactions(): void
    {
        $t = $this->transaction('-500.00', 'BAM', ['description' => 'Isplata plata', 'kind' => 'external', 'classified_by' => 'rule']);
        $m = $this->transaction('-500.00', 'BAM', ['description' => 'Isplata plata', 'kind' => 'external', 'classified_by' => 'rule', 'match_status' => 'matched']);
        $this->artisan('banking:reclassify')->assertSuccessful();
        $this->assertSame(['payroll', 'external'], [$t->fresh()->kind, $m->fresh()->kind]);
    }

    public function test_screen_shows_payroll_only_with_permission_and_controls_report_missing_contributions(): void
    {
        $codes = fn () => collect(app(ControlsService::class)->collect($this->org, $this->today)['items'])->pluck('code');
        $this->assertContains('payroll_missing', $codes());
        $this->booked('2026-11-10', '-12345.00', 'Isplata plata');
        $this->sync();
        $this->assertNotContains('payroll_missing', $codes());
        $this->assertContains('payroll_contrib_missing', $codes());
        $this->actingAs($this->milos)->get('/fiksni-troskovi')->assertOk()->assertSee('12.345,00')->assertSee('11/2026');
        $this->actingAs($this->ena)->get('/fiksni-troskovi')->assertOk()->assertDontSee('12.345,00')->assertDontSee('Plate i doprinosi s izvoda');
        $this->actingAs($this->milos)->post('/fiksni-troskovi', ['name' => 'Plate', 'kind' => 'payroll', 'currency' => 'BAM', 'interval_months' => 1, 'first_due_on' => '2026-12-20'])->assertSessionHasErrors('kind');
    }
}
