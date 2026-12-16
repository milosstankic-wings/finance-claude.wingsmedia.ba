<?php

namespace Tests\Feature\Erp;

use App\Domain\Erp\PackageIngest;
use App\Domain\Invoices\AllocationService;
use App\Models\BankAccount;
use App\Models\Bank;
use App\Models\ErpDiscrepancy;
use App\Models\ErpSource;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\Statement;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Fakture i otvorene stavke iz PANTHEON-a: nova faktura ulazi, postojeća se povezuje, razlika ostaje vidljiva, ERP ne mijenja tiho. */
class ErpInvoiceMappingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private ErpSource $source;

    private Partner $partner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::create(['name' => 'Test org', 'tax_id' => '4600000000000', 'is_default' => true]);
        $this->source = ErpSource::create(['organization_id' => $this->org->id, 'code' => 'pantheon', 'name' => 'PANTHEON', 'driver' => 'connector']);
        $this->partner = Partner::create(['organization_id' => $this->org->id, 'name' => 'Kupac d.o.o.', 'normalized_name' => 'kupac d.o.o.', 'tax_id' => '4601111111111', 'is_customer' => true, 'erp_source_id' => '100']);
    }

    private function ingest(array $records, int $seq = 1): array
    {
        return app(PackageIngest::class)->ingest($this->source, ['source' => 'pantheon', 'package_id' => 'p-'.$seq, 'sequence' => $seq, 'records' => $records]);
    }

    public function test_outgoing_invoice_from_erp_becomes_approved_receivable_and_is_linked_on_repeat(): void
    {
        $this->ingest([['entity' => 'invoice_out', 'source_id' => 'IZ-1', 'payload' => ['number' => '26-3000-000120', 'partner_source_id' => '100', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-31', 'currency' => 'BAM', 'net_amount' => '1000.00', 'tax_amount' => '170.00', 'gross_amount' => '1170.00']]]);

        $invoice = Invoice::first();
        $this->assertSame('receivable', $invoice->direction);
        $this->assertSame('approved', $invoice->status);
        $this->assertSame('IZ-1', $invoice->erp_source_id);
        $this->assertSame('1170.0000', $invoice->gross_amount);
        $this->assertNotNull($invoice->erp_reconciled_at);

        // Isti zapis ponovo (drugi paket, isti sadržaj): ništa novo
        $this->ingest([['entity' => 'invoice_out', 'source_id' => 'IZ-1', 'payload' => ['number' => '26-3000-000120', 'partner_source_id' => '100', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-31', 'currency' => 'BAM', 'net_amount' => '1000.00', 'tax_amount' => '170.00', 'gross_amount' => '1170.00']]], 2);
        $this->assertSame(1, Invoice::count());
        $this->assertSame(0, ErpDiscrepancy::count());
    }

    public function test_existing_app_invoice_is_linked_by_number_and_difference_stays_visible(): void
    {
        $app = Invoice::create(['organization_id' => $this->org->id, 'partner_id' => $this->partner->id, 'direction' => 'receivable', 'type' => 'invoice', 'number' => '26-3000-000121', 'normalized_number' => \App\Domain\Invoices\InvoiceNumber::normalize('26-3000-000121'), 'fiscal_year' => 2026, 'issue_date' => '2026-12-02', 'due_date' => '2026-12-20', 'currency' => 'BAM', 'gross_amount' => '500.0000', 'status' => 'approved', 'version' => 1, 'lock_version' => 1]);

        $this->ingest([['entity' => 'invoice_out', 'source_id' => 'IZ-2', 'payload' => ['number' => '26-3000-000121', 'partner_source_id' => '100', 'issue_date' => '2026-12-02', 'due_date' => '2026-12-20', 'currency' => 'BAM', 'gross_amount' => '550.00']]]);

        $this->assertSame(1, Invoice::count(), 'povezano, nije duplirano');
        $this->assertSame('IZ-2', $app->fresh()->erp_source_id);
        $this->assertSame('500.0000', $app->fresh()->gross_amount, 'ERP ne mijenja tiho iznos');
        $this->assertDatabaseHas('erp_discrepancies', ['subject_id' => $app->id, 'field' => 'gross_amount', 'app_value' => '500.00', 'erp_value' => '550.00', 'status' => 'open']);
        $this->assertNull($app->fresh()->erp_reconciled_at);

        // Ponovljena ista razlika se ne prijavljuje dvaput
        $this->ingest([['entity' => 'invoice_out', 'source_id' => 'IZ-2', 'source_version' => '2', 'payload' => ['number' => '26-3000-000121', 'partner_source_id' => '100', 'issue_date' => '2026-12-02', 'due_date' => '2026-12-20', 'currency' => 'BAM', 'gross_amount' => '550.00']]], 2);
        $this->assertSame(1, ErpDiscrepancy::count());
    }

    public function test_open_item_compares_with_app_open_amount(): void
    {
        $this->ingest([['entity' => 'invoice_out', 'source_id' => 'IZ-3', 'payload' => ['number' => '26-3000-000122', 'partner_source_id' => '100', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-31', 'currency' => 'BAM', 'gross_amount' => '300.00']]]);
        $invoice = Invoice::first();

        $this->ingest([['entity' => 'open_item', 'source_id' => 'OS-1', 'payload' => ['partner_source_id' => '100', 'document_source_id' => 'IZ-3', 'due_date' => '2026-12-31', 'amount' => '300.00', 'paid' => '0.00', 'remaining' => '300.00', 'currency' => 'BAM', 'as_of' => '2026-12-16']]], 2);
        $this->assertSame(0, ErpDiscrepancy::count());

        // Aplikacija zna za uplatu 100, ERP još ne: razlika 200 ≠ 300
        $milos = User::create(['name' => 'Miloš', 'email' => 'm@test.local', 'password' => 'x', 'organization_id' => $this->org->id]);
        $bank = Bank::create(['code' => 'nlb', 'name' => 'NLB']);
        $account = BankAccount::create(['organization_id' => $this->org->id, 'bank_id' => $bank->id, 'name' => 'NLB KM', 'account_number' => '1', 'iban' => 'BA391', 'currency' => 'BAM', 'type' => 'current', 'overdraft_limit' => '0']);
        $statement = Statement::create(['bank_account_id' => $account->id, 'statement_number' => '1', 'fiscal_year' => 2026, 'statement_date' => '2026-12-10', 'status' => 'accepted', 'parser' => 'test', 'source' => 'upload', 'content_hash' => 'h1']);
        $tx = Transaction::create(['organization_id' => $this->org->id, 'bank_account_id' => $account->id, 'statement_id' => $statement->id, 'booked_on' => '2026-12-10', 'amount' => '100.00', 'currency' => 'BAM', 'description' => 'uplata', 'kind' => 'external']);
        app(AllocationService::class)->allocatePayment($invoice, $tx, '100.00', $milos);

        $this->ingest([['entity' => 'open_item', 'source_id' => 'OS-1', 'payload' => ['partner_source_id' => '100', 'document_source_id' => 'IZ-3', 'due_date' => '2026-12-31', 'amount' => '300.00', 'paid' => '0.00', 'remaining' => '300.00', 'currency' => 'BAM', 'as_of' => '2026-12-17']]], 3);
        $this->assertDatabaseHas('erp_discrepancies', ['subject_id' => $invoice->id, 'field' => 'open_amount', 'app_value' => '200.00', 'erp_value' => '300.00']);
    }

    public function test_record_without_partner_waits_as_pending(): void
    {
        $this->ingest([['entity' => 'invoice_in', 'source_id' => 'UL-9', 'payload' => ['number' => 'X-1', 'partner_source_id' => '999', 'gross_amount' => '10.00']]]);
        $this->assertSame(0, Invoice::count());
        $this->assertDatabaseHas('erp_records', ['source_id' => 'UL-9', 'map_status' => 'pending']);
    }

    public function test_pending_invoice_is_mapped_when_partner_arrives_later(): void
    {
        $invoice = fn (string $gross) => ['entity' => 'invoice_in', 'source_id' => 'UL-9', 'payload' => ['number' => 'X-1', 'partner_source_id' => '999', 'issue_date' => '2026-12-01', 'gross_amount' => $gross]];
        $this->ingest([$invoice('10.00')]);
        $this->ingest([$invoice('12.00')], 2); // ispravljena u ERP-u dok je čekala: važi posljednja verzija
        $this->assertSame(0, Invoice::count());

        $this->ingest([['entity' => 'partner', 'source_id' => '999', 'payload' => ['name' => 'Novi dobavljač d.o.o.', 'is_supplier' => 1]]], 3);

        $this->assertSame(1, Invoice::count());
        $this->assertSame('12.0000', Invoice::first()->gross_amount);
        $this->assertSame(0, ErpDiscrepancy::count());
    }
}
