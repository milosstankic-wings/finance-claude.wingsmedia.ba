<?php

namespace Tests\Feature\Receivables;

use App\Domain\Access\Scope;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Partners\PartnerService;
use App\Domain\Receivables\Aging;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Partner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Naplata (codex 4.4): razredi kašnjenja, zbir po valuti, limit kupca, obećana uplata, prodaja vidi samo svoje kupce. */
class AgingTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private Partner $customerA;

    private Partner $customerB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        $partners = app(PartnerService::class);
        $this->customerA = $partners->findOrCreate($this->org, ['name' => 'Kupac A', 'tax_id' => 'A1', 'is_customer' => true, 'default_currency' => 'BAM'], $this->ena);
        $this->customerB = $partners->findOrCreate($this->org, ['name' => 'Kupac B', 'tax_id' => 'B1', 'is_customer' => true, 'default_currency' => 'BAM'], $this->ena);
        $this->customerA->forceFill(['owner_user_id' => $this->marko->id])->save();
        $service = app(InvoiceService::class);
        $today = Carbon::today();
        foreach ([
            ['A-1', $this->customerA, '100.00', $today->copy()->addDays(5)],   // nedospjelo
            ['A-2', $this->customerA, '200.00', $today->copy()->subDays(10)],  // 1–15
            ['A-3', $this->customerA, '300.00', $today->copy()->subDays(45)],  // 31–60
            ['B-1', $this->customerB, '400.00', $today->copy()->subDays(100)], // preko 90
        ] as [$number, $partner, $amount, $due]) {
            $service->create($this->invoiceData(['number' => $number, 'partner_id' => $partner->id, 'direction' => 'receivable', 'currency' => 'BAM', 'gross_amount' => $amount, 'issue_date' => $due->copy()->subDays(30)->toDateString(), 'due_date' => $due->toDateString()]), $this->ena);
        }
    }

    public function test_buckets_and_totals_per_currency(): void
    {
        $data = app(Aging::class)->build($this->org, Scope::forUser($this->milos), Carbon::today());

        $this->assertSame('100.0000', $data['totals']['BAM']['current']);
        $this->assertSame('200.0000', $data['totals']['BAM']['d1_15']);
        $this->assertSame('300.0000', $data['totals']['BAM']['d31_60']);
        $this->assertSame('400.0000', $data['totals']['BAM']['d90p']);
        $this->assertSame('1000.0000', $data['totals']['BAM']['total']);
        $this->assertSame('Kupac B', $data['customers']->first()['partner']->name, 'najveće kašnjenje prvo');
        $this->assertSame(100, $data['customers']->first()['max_days_overdue']);
    }

    public function test_sales_sees_only_own_customers(): void
    {
        $data = app(Aging::class)->build($this->org, Scope::forUser($this->marko), Carbon::today());
        $this->assertSame(['Kupac A'], $data['customers']->pluck('partner.name')->all());

        $this->actingAs($this->marko)->get('/naplata')->assertOk()->assertSee('Kupac A')->assertDontSee('Kupac B');
        $this->actingAs($this->milos)->get('/naplata')->assertOk()->assertSee('Kupac B');
    }

    public function test_limit_is_flagged_when_exposure_exceeds_it_and_null_means_no_limit(): void
    {
        $this->actingAs($this->milos)->post('/naplata/kupac/'.$this->customerA->id.'/limit', ['credit_limit' => '500', 'customer_kind' => 'tender', 'reason' => 'ugovor'])->assertRedirect();
        $this->assertSame('500.0000', $this->customerA->fresh()->credit_limit);
        $data = app(Aging::class)->build($this->org, Scope::forUser($this->milos), Carbon::today());
        $a = $data['customers']->firstWhere('partner.id', $this->customerA->id);
        $this->assertTrue($a['over_limit'], '600 otvoreno > 500 limita');
        $this->assertSame('tender', $a['kind']);
        $b = $data['customers']->firstWhere('partner.id', $this->customerB->id);
        $this->assertNull($b['limit']);
        $this->assertFalse($b['over_limit']);
        $this->assertTrue(AuditLog::where('action', 'partner.limit')->exists());

        $this->actingAs($this->marko)->post('/naplata/kupac/'.$this->customerA->id.'/limit', ['credit_limit' => '1'])->assertForbidden();
    }

    public function test_promise_is_recorded_only_within_scope_and_broken_promise_is_flagged(): void
    {
        $a2 = Invoice::where('number', 'A-2')->first();
        $b1 = Invoice::where('number', 'B-1')->first();
        $yesterday = Carbon::yesterday()->toDateString();

        $this->actingAs($this->marko)->post("/naplata/{$a2->id}/obecanje", ['promised_on' => $yesterday, 'note' => 'telefon, direktor'])->assertRedirect();
        $this->assertSame($yesterday, $a2->fresh()->promised_on->toDateString());
        $this->assertSame($this->marko->id, $a2->fresh()->promised_by);
        $this->actingAs($this->marko)->post("/naplata/{$b1->id}/obecanje", ['promised_on' => $yesterday])->assertNotFound();

        $data = app(Aging::class)->build($this->org, Scope::forUser($this->milos), Carbon::today());
        $a = $data['customers']->firstWhere('partner.id', $this->customerA->id);
        $this->assertSame(1, $a['promises_broken']);
        $this->assertTrue(AuditLog::where('action', 'receivable.promise')->exists());
    }

    public function test_export_follows_scope(): void
    {
        $r = $this->actingAs($this->marko)->get('/naplata?export=csv');
        $r->assertOk();
        $csv = $r->streamedContent();
        $this->assertStringContainsString('A-2', $csv);
        $this->assertStringNotContainsString('B-1', $csv);
    }
}
