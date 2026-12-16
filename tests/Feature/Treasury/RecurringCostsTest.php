<?php

namespace Tests\Feature\Treasury;

use App\Domain\Controls\ControlsService;
use App\Domain\Treasury\DecisionQueue;
use App\Domain\Treasury\PlanEventSync;
use App\Domain\Treasury\RecurringCosts;
use App\Models\Invoice;
use App\Models\PlanEvent;
use App\Models\RecurringCost;
use App\Models\Scenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Plate i fiksni troškovi: odlivi nastaju sami, jednom po dospijeću, uz prava na plate. */
class RecurringCostsTest extends TestCase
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

    private function cost(array $data = []): RecurringCost
    {
        return app(RecurringCosts::class)->create($this->org, array_merge(['kind' => 'rent', 'name' => 'Najam', 'currency' => 'BAM', 'interval_months' => 1, 'first_due_on' => '2026-12-31', 'amount' => '1000.00'], $data), $this->milos);
    }

    private function sync(): void
    {
        app(PlanEventSync::class)->sync($this->org, Carbon::today());
    }

    private function events(RecurringCost $cost)
    {
        return PlanEvent::where('source_type', RecurringCost::class)->where('source_id', $cost->id)->orderBy('due_on')->orderBy('id')->get();
    }

    public function test_monthly_cost_becomes_one_outflow_per_due_date_and_sync_is_repeatable(): void
    {
        $cost = $this->cost();
        $this->sync();
        $this->sync();
        $events = $this->events($cost);
        $this->assertCount(18, $events); // 31.12.2026. do 31.5.2028; horizont je do 16.6.2028.
        $this->assertSame(['2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31'], $events->take(4)->map(fn ($e) => $e->due_on->toDateString())->all());
        $this->assertSame('-1000.0000', $events[0]->amount);
        $this->assertSame('confirmed', $events[0]->certainty);
    }

    public function test_new_amount_applies_only_from_its_date(): void
    {
        $cost = $this->cost();
        $this->sync();
        app(RecurringCosts::class)->changeAmount($cost, '1200.00', Carbon::parse('2027-02-01'), $this->milos, 'nova cijena');
        $this->sync();
        $this->assertSame(['-1000.0000', '-1000.0000', '-1200.0000'], $this->events($cost)->take(3)->pluck('amount')->all());
        $this->assertCount(2, $cost->amounts()->get());
    }

    public function test_ended_cost_leaves_plan_but_unpaid_past_due_stays(): void
    {
        $cost = $this->cost(['first_due_on' => '2026-12-10']);
        $this->sync();
        app(RecurringCosts::class)->end($cost, $this->today, $this->milos);
        $this->sync();
        $open = $this->events($cost)->whereIn('status', ['planned', 'overdue'])->values();
        $this->assertCount(1, $open);
        $this->assertSame('overdue', $open[0]->status);
        $this->assertSame(6, $open[0]->days_overdue);
        $this->assertSame('2026-12-16', $open[0]->expected_on->toDateString());
    }

    public function test_unknown_amount_is_not_zero_it_blocks_confirmation(): void
    {
        $cost = $this->cost(['amount' => null, 'name' => 'Tajni naziv']);
        $this->sync();
        $this->assertCount(0, $this->events($cost));
        $spend = app(DecisionQueue::class)->today($this->org, Scenario::first(), $this->today)['spend'];
        $this->assertStringContainsString('1 fiksnih troškova bez iznosa', implode(' ', $spend->missingInputs));
        $this->assertStringNotContainsString('Tajni naziv', implode(' ', $spend->missingInputs));
        $this->assertSame(1, app(RecurringCosts::class)->monthly(RecurringCost::with('amounts')->get(), $this->today)['unknown']);
    }

    public function test_monthly_total_spreads_quarterly_and_yearly_costs(): void
    {
        $this->cost();
        $this->cost(['kind' => 'insurance', 'interval_months' => 12, 'amount' => '1200.00']);
        $this->cost(['kind' => 'subscription', 'interval_months' => 3, 'amount' => '300.00']);
        $m = app(RecurringCosts::class)->monthly(RecurringCost::with('amounts')->get(), $this->today);
        $this->assertSame('1200.0000', $m['total']);
        $this->assertSame('100.0000', $m['by_kind']['insurance']);
    }

    public function test_paid_by_statement_transaction_closes_one_due_date_and_can_be_undone(): void
    {
        $cost = $this->cost(['first_due_on' => '2026-12-15', 'currency' => 'EUR']);
        $this->sync();
        $tx = $this->transaction('-1000.00', 'EUR');
        [$dec, $jan] = [$this->events($cost)[0], $this->events($cost)[1]];
        $this->actingAs($this->milos)->get('/fiksni-troskovi')->assertOk()->assertSee('izvod 16.12.2026');
        $this->actingAs($this->milos)->post("/fiksni-troskovi/dospijece/{$dec->id}/placeno", ['transaction_id' => $tx->id])->assertSessionHas('status');
        $this->sync();
        $this->assertSame('realized', $dec->fresh()->status);
        $this->assertSame('matched', $tx->fresh()->match_status);
        $this->actingAs($this->milos)->post("/fiksni-troskovi/dospijece/{$jan->id}/placeno", ['transaction_id' => $tx->id])->assertSessionHas('error');
        $this->assertSame('planned', $jan->fresh()->status);

        $this->actingAs($this->milos)->post("/fiksni-troskovi/dospijece/{$dec->id}/vrati")->assertSessionHas('status');
        $this->assertSame('overdue', $dec->fresh()->status);
        $this->assertSame('unmatched', $tx->fresh()->match_status);
    }

    public function test_invoice_from_the_supplier_replaces_planned_amount_for_that_month(): void
    {
        $cost = $this->cost(['partner_id' => $this->supplier->id, 'arrives_as_invoice' => true]);
        $this->sync();
        $invoice = Invoice::create($this->invoiceData(['number' => 'N-12', 'currency' => 'BAM', 'due_date' => '2026-12-28', 'normalized_number' => 'N12', 'fiscal_year' => 2026, 'status' => 'approved']));
        $this->sync();
        $events = $this->events($cost);
        $this->assertSame('cancelled', $events[0]->status);
        $this->assertSame('planned', $events[1]->status);
        $invoice->update(['status' => 'cancelled']);
        $this->sync();
        $this->assertSame('planned', $events[0]->fresh()->status, 'stornirana faktura vraća planirani iznos');
        $this->assertNull($events[0]->fresh()->note);
    }

    public function test_postponement_and_partial_payment_survive_sync(): void
    {
        $cost = $this->cost();
        $this->sync();
        $queue = app(DecisionQueue::class);
        [$dec, $jan] = [$this->events($cost)[0], $this->events($cost)[1]];
        $queue->decide($jan, 'postpone', $this->milos->id, $this->today, null, Carbon::parse('2027-02-05'));
        $queue->decide($dec, 'partial', $this->milos->id, $this->today, '400.00', Carbon::parse('2027-01-10'));
        $this->sync();
        $this->assertSame('2027-02-05', $jan->fresh()->expected_on->toDateString());
        $december = $this->events($cost)->filter(fn ($e) => $e->due_on->toDateString() === '2026-12-31');
        $this->assertEqualsCanonicalizing(['-600.0000', '-400.0000'], $december->pluck('amount')->all());
        $this->assertSame('2027-01-10', $dec->fresh()->expected_on->toDateString());
    }

    public function test_payroll_is_hidden_without_payroll_permission_everywhere(): void
    {
        $this->cost();
        $this->cost(['kind' => 'payroll', 'name' => 'Plate radnika', 'amount' => '18000.00', 'first_due_on' => '2026-12-17']);
        $this->sync();
        foreach (['/fiksni-troskovi', '/plan', route('today')] as $url) {
            $this->actingAs($this->ena)->get($url)->assertOk()->assertDontSee('Plate radnika');
        }
        $this->actingAs($this->ena)->get('/fiksni-troskovi')->assertDontSee('18.000,00');
        $this->actingAs($this->milos)->get('/plan')->assertSee('Plate radnika');
        $this->actingAs($this->milos)->get('/fiksni-troskovi')->assertSee('Plate radnika');
        $this->actingAs($this->ena)->post('/fiksni-troskovi', ['name' => 'X', 'kind' => 'rent', 'currency' => 'BAM', 'interval_months' => 1, 'first_due_on' => '2026-12-20'])->assertForbidden();
        $this->actingAs($this->marko)->get('/fiksni-troskovi')->assertForbidden();
    }

    public function test_entry_form_validates_amount_and_supplier(): void
    {
        $base = ['name' => 'Struja', 'kind' => 'utilities', 'currency' => 'BAM', 'interval_months' => 1, 'first_due_on' => '2026-12-20'];
        $this->actingAs($this->milos)->post('/fiksni-troskovi', $base + ['amount' => 'abc'])->assertSessionHasErrors('amount');
        $this->actingAs($this->milos)->post('/fiksni-troskovi', $base + ['amount' => '-5'])->assertSessionHasErrors('amount');
        $this->actingAs($this->milos)->post('/fiksni-troskovi', $base + ['amount' => '350,50', 'arrives_as_invoice' => 1])->assertSessionHasErrors('partner_id');
        $this->actingAs($this->milos)->post('/fiksni-troskovi', $base + ['amount' => '1.350,50'])->assertSessionHasNoErrors();
        $this->assertSame('1350.5000', RecurringCost::firstOrFail()->amounts->first()->amount);
        $this->assertSame(18, PlanEvent::where('kind', 'utilities')->count());
    }

    public function test_controls_report_missing_payroll_and_overdue_costs(): void
    {
        $codes = fn () => collect(app(ControlsService::class)->collect($this->org, $this->today)['items'])->pluck('code');
        $this->assertContains('payroll_missing', $codes());
        $this->cost(['kind' => 'payroll', 'first_due_on' => '2026-12-10']);
        $this->sync();
        $this->assertNotContains('payroll_missing', $codes());
        $this->assertContains('recurring_overdue', $codes());
    }
}
