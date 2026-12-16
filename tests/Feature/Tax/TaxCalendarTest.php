<?php

namespace Tests\Feature\Tax;

use App\Domain\Invoices\InvoiceService;
use App\Domain\Partners\PartnerService;
use App\Domain\Tax\TaxCalendar;
use App\Models\AuditLog;
use App\Models\PlanEvent;
use App\Models\TaxObligation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Poreski kalendar: PDV iz faktura, nepoznato ostaje nepoznato, potvrda knjigovođe, pravila po datumu, plan. */
class TaxCalendarTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        $this->today = Carbon::create(2026, 12, 16);
        Carbon::setTestNow($this->today);
        $customer = app(PartnerService::class)->findOrCreate($this->org, ['name' => 'Kupac', 'tax_id' => 'K1', 'is_customer' => true], $this->ena);
        $service = app(InvoiceService::class);
        // Novembar: izlazni PDV 170, ulazni 34 + jedna faktura bez PDV polja
        $service->create($this->invoiceData(['number' => 'OUT-1', 'partner_id' => $customer->id, 'direction' => 'receivable', 'currency' => 'BAM', 'net_amount' => '1000.00', 'tax_amount' => '170.00', 'gross_amount' => '1170.00', 'issue_date' => '2026-11-05', 'due_date' => '2026-12-05']), $this->ena);
        $service->create($this->invoiceData(['number' => 'IN-1', 'currency' => 'BAM', 'net_amount' => '200.00', 'tax_amount' => '34.00', 'gross_amount' => '234.00', 'issue_date' => '2026-11-10', 'due_date' => '2026-12-10']), $this->ena);
        $service->create($this->invoiceData(['number' => 'IN-2', 'currency' => 'BAM', 'gross_amount' => '50.00', 'issue_date' => '2026-11-12', 'due_date' => '2026-12-12']), $this->ena);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_vat_estimate_is_output_minus_input_and_missing_fields_are_reported_not_assumed(): void
    {
        $calendar = app(TaxCalendar::class);
        $calendar->refresh($this->org, $this->today);

        $nov = TaxObligation::where('kind', 'vat')->whereDate('period_start', '2026-11-01')->first();
        $this->assertSame('136.0000', $nov->estimated_amount);
        $this->assertSame('2026-12-10', $nov->due_on->toDateString());
        $this->assertSame(1, $nov->basis['invoices_without_tax']);
        $this->assertFalse($nov->basis['complete']);
        $this->assertSame('estimated', $nov->status);

        $oct = TaxObligation::where('kind', 'vat')->whereDate('period_start', '2026-10-01')->first();
        $this->assertNull($oct->estimated_amount, 'bez faktura nema procjene, ne nula');

        $advance = TaxObligation::where('kind', 'profit_advance')->whereDate('period_start', '2026-11-01')->first();
        $this->assertNull($advance->estimated_amount, 'akontacija nepoznata dok knjigovođa ne unese');
        $this->assertSame(0, PlanEvent::where('source_type', TaxObligation::class)->where('source_id', $advance->id)->count(), 'nepoznato ne ide u plan');

        $event = PlanEvent::where('source_type', TaxObligation::class)->where('source_id', $nov->id)->first();
        $this->assertSame('tax', $event->kind);
        $this->assertSame('-136.0000', $event->amount);
        $this->assertSame('estimated', $event->certainty);
        $this->assertSame('overdue', $event->status, '10.12. je prošao na 16.12.');
    }

    public function test_accountant_confirms_amount_and_plan_follows_confirmation(): void
    {
        app(TaxCalendar::class)->refresh($this->org, $this->today);
        $nov = TaxObligation::where('kind', 'vat')->whereDate('period_start', '2026-11-01')->first();

        $this->actingAs($this->knjigovodja)->post("/porezi/{$nov->id}/potvrdi", ['confirmed_amount' => '140,50', 'note' => 'prijava'])->assertRedirect();
        $nov->refresh();
        $this->assertSame('140.5000', $nov->confirmed_amount);
        $this->assertSame('confirmed', $nov->status);
        $event = PlanEvent::where('source_type', TaxObligation::class)->where('source_id', $nov->id)->first();
        $this->assertSame('-140.5000', $event->amount);
        $this->assertSame('confirmed', $event->certainty);
        $this->assertTrue(AuditLog::where('action', 'tax.confirmed')->exists());

        // Ponovno osvježavanje ne gazi potvrdu
        app(TaxCalendar::class)->refresh($this->org, $this->today);
        $this->assertSame('140.5000', $nov->fresh()->confirmed_amount);

        $this->actingAs($this->knjigovodja)->post("/porezi/{$nov->id}/placeno")->assertRedirect();
        $this->assertSame('paid', $nov->fresh()->status);
        $this->assertSame('realized', $event->fresh()->status);

        $this->actingAs($this->ena)->post("/porezi/{$nov->id}/potvrdi", ['confirmed_amount' => '1'])->assertForbidden();
    }

    public function test_rule_versions_by_date_and_fixed_advance_enters_plan(): void
    {
        $this->actingAs($this->knjigovodja)->post('/porezi/pravilo', ['kind' => 'profit_advance', 'valid_from' => '2026-07-01', 'fixed_amount' => '800', 'due_day' => 10, 'due_month_offset' => 1, 'reason' => 'rješenje'])->assertRedirect();

        $jun = TaxObligation::where('kind', 'profit_advance')->whereDate('period_start', '2026-06-01')->first();
        $nov = TaxObligation::where('kind', 'profit_advance')->whereDate('period_start', '2026-11-01')->first();
        $this->assertNull($jun->estimated_amount, 'prije važenja pravila iznos ostaje nepoznat');
        $this->assertSame('800.0000', $nov->estimated_amount);
        $this->assertSame('-800.0000', PlanEvent::where('source_type', TaxObligation::class)->where('source_id', $nov->id)->value('amount'));
        $this->assertTrue(AuditLog::where('action', 'tax.rule')->exists());
    }

    public function test_refund_is_not_an_outflow(): void
    {
        app(InvoiceService::class)->create($this->invoiceData(['number' => 'IN-3', 'currency' => 'BAM', 'net_amount' => '5000.00', 'tax_amount' => '850.00', 'gross_amount' => '5850.00', 'issue_date' => '2026-11-20', 'due_date' => '2026-12-20']), $this->ena);
        app(TaxCalendar::class)->refresh($this->org, $this->today);
        $nov = TaxObligation::where('kind', 'vat')->whereDate('period_start', '2026-11-01')->first();
        $this->assertSame('-714.0000', $nov->estimated_amount);
        $this->assertSame('refund', $nov->status);
        $event = PlanEvent::where('source_type', TaxObligation::class)->where('source_id', $nov->id)->first();
        $this->assertSame('714.0000', $event->amount, 'povrat je priliv');
        $this->assertSame('estimated', $event->certainty, 'procijenjeni priliv ne ulazi u „koliko smijem danas“');
    }

    public function test_screen_requires_tax_view(): void
    {
        $this->actingAs($this->knjigovodja)->get('/porezi')->assertOk()->assertSee('PDV');
        $this->actingAs($this->marko)->get('/porezi')->assertForbidden();
    }
}
