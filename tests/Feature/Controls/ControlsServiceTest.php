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

    public function test_clean_state_has_only_statement_missing_for_account_without_statements(): void
    {
        $r = app(ControlsService::class)->collect($this->org, Carbon::today());
        $this->assertSame(['statement_missing'], collect($r['items'])->pluck('code')->unique()->values()->all());
    }
}
