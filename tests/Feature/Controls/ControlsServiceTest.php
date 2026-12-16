<?php

namespace Tests\Feature\Controls;

use App\Domain\Controls\ControlsService;
use App\Domain\Invoices\InvoiceService;
use App\Models\Statement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Kontrole skupljaju izuzetke s razlogom i linkom; ništa ne popravljaju same. */
class ControlsServiceTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
    }

    public function test_missing_statement_and_review_statement_are_listed_with_links(): void
    {
        Statement::create(['bank_account_id' => $this->account->id, 'statement_number' => '7', 'fiscal_year' => (int) now()->format('Y'), 'statement_date' => now()->subDays(1)->toDateString(), 'status' => Statement::STATUS_NEEDS_REVIEW, 'parser' => 'test', 'source' => 'upload', 'content_hash' => 'x', 'control_results' => [['code' => 'balance_equation', 'ok' => false, 'message' => 'Jednačina stanja ne prolazi.', 'expected' => '10', 'actual' => '9']]]);

        $r = app(ControlsService::class)->collect($this->org, Carbon::today());
        $codes = collect($r['items'])->pluck('code')->all();

        $this->assertContains('statement_missing', $codes, 'račun bez prihvaćenog izvoda');
        $this->assertContains('statement_review', $codes);
        $review = collect($r['items'])->firstWhere('code', 'statement_review');
        $this->assertStringContainsString('Jednačina stanja', $review->message);
        $this->assertStringContainsString('/banke/izvod/', $review->url);
        $this->assertSame('bad', $review->severity);
    }

    public function test_invoice_without_due_date_and_sum_mismatch_are_listed(): void
    {
        $service = app(InvoiceService::class);
        $service->create($this->invoiceData(['number' => 'NODUE', 'due_date' => null]), $this->ena);
        $bad = $service->create($this->invoiceData(['number' => 'SUM-1', 'net_amount' => '900.00', 'tax_amount' => '50.00', 'gross_amount' => '1000.00']), $this->ena);
        $bad->forceFill(['sum_mismatch_note' => 'Zbir stavki 900,00 + porez 50,00 = 950,00, a ukupno je 1.000,00.'])->save();

        $r = app(ControlsService::class)->collect($this->org, Carbon::today());
        $codes = collect($r['items'])->pluck('code')->all();

        $this->assertContains('invoice_sum', $codes);
        $this->assertContains('invoice_no_due', $codes);
        $this->assertGreaterThanOrEqual(1, $r['info']['counts']['bad']);
    }

    public function test_clean_state_reports_only_missing_statement_and_missing_payroll(): void
    {
        $r = app(ControlsService::class)->collect($this->org, Carbon::today());
        $this->assertSame(['statement_missing', 'payroll_missing'], collect($r['items'])->pluck('code')->unique()->values()->all());
    }

    /** Codex test 9: nedostaje izvod ili kasni ERP → upozorenje s datumom zadnjeg pouzdanog presjeka; zaključen mjesec se ne mijenja tiho. */
    public function test_codex_9_nedostaje_izvod_kasni_erp_i_zakljucan_mjesec_nisu_tihi(): void
    {
        $today = Carbon::parse('2026-12-16');
        \App\Models\ErpSource::create(['organization_id' => $this->org->id, 'code' => 'pantheon', 'name' => 'PANTHEON', 'driver' => 'connector', 'last_package_at' => '2026-12-10 06:00:00', 'last_reliable_cutoff' => '2026-12-09 23:59:59']);
        \App\Models\PeriodLock::create(['organization_id' => $this->org->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'source' => 'accountant', 'locked_at' => '2026-12-05 10:00:00']);
        // Faktura s datumom u zaključanom novembru, unesena poslije zaključavanja
        app(InvoiceService::class)->create($this->invoiceData(['number' => 'KASNA-11', 'issue_date' => '2026-11-20', 'due_date' => '2026-12-20']), $this->ena);

        $r = app(ControlsService::class)->collect($this->org, $today);
        $byCode = collect($r['items'])->keyBy('code');

        $this->assertTrue($byCode->has('statement_missing'), 'račun bez izvoda');
        $erp = $byCode->get('erp_stale');
        $this->assertNotNull($erp, 'ERP paket star 6 dana, dozvoljeno 2');
        $this->assertStringContainsString('09.12.2026', $erp->message, 'datum zadnjeg pouzdanog presjeka');
        $lock = $byCode->get('locked_period_change');
        $this->assertNotNull($lock, 'promjena u zaključanom periodu je vidljiva, ne tiha');
        $this->assertSame('bad', $lock->severity);
        $this->assertStringContainsString('1 faktura', $lock->message);
        $this->assertSame('2026-11-30', $r['info']['locks']->first()->period_end->toDateString());
    }
}
