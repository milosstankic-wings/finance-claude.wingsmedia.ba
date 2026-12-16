<?php

namespace Tests\Feature\Export;

use App\Domain\Invoices\InvoiceService;
use App\Models\ExportLog;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Izvoz poštuje ista prava kao ekran, bilježi se u exports_log i prati filter. */
class ExportTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        $service = app(InvoiceService::class);
        $service->create($this->invoiceData(['number' => 'E-1', 'gross_amount' => '1234.56']), $this->ena);
        $service->create($this->invoiceData(['number' => 'E-2', 'gross_amount' => '10.00']), $this->ena);
    }

    public function test_csv_export_of_filtered_invoices_is_logged(): void
    {
        $response = $this->actingAs($this->milos)->get('/obaveze?direction=payable&q=E-1&export=csv');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $csv = $response->streamedContent();
        $this->assertStringContainsString('E-1', $csv);
        $this->assertStringNotContainsString('E-2', $csv, 'filter se poštuje');
        $this->assertStringContainsString('1234,56', $csv);
        $log = ExportLog::first();
        $this->assertSame('obaveze', $log->subject);
        $this->assertSame(1, $log->row_count);
        $this->assertSame('E-1', $log->filters['q']);
        $this->assertFalse($log->sensitive);
    }

    public function test_xlsx_export_streams_a_workbook(): void
    {
        $response = $this->actingAs($this->milos)->get('/obaveze?export=xlsx');

        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('content-type'));
        $this->assertStringStartsWith('PK', $response->streamedContent(), 'XLSX je zip');
    }

    public function test_bank_transactions_export_requires_sensitive_export_right(): void
    {
        Transaction::create(['organization_id' => $this->org->id, 'bank_account_id' => $this->account->id, 'booked_on' => now()->toDateString(), 'amount' => '-5.00', 'currency' => 'EUR', 'description' => 'naknada', 'kind' => 'fee', 'counterparty_account' => 'BA390000000000000001']);

        $this->actingAs($this->knjigovodja)->get('/banke/racun/'.$this->account->id.'?export=csv')->assertOk();
        $this->assertTrue(ExportLog::first()->sensitive);

        $this->actingAs($this->ena)->get('/banke/racun/'.$this->account->id.'?export=csv')->assertForbidden();
    }

    public function test_marketing_cannot_export_invoices_it_cannot_see(): void
    {
        $this->actingAs($this->marketing)->get('/obaveze?export=csv')->assertForbidden();
    }
}
