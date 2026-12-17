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

    private function out(string $id, string $gross, array $extra = []): array
    {
        return ['entity' => 'invoice_out', 'source_id' => $id, 'payload' => $extra + ['number' => '26-3000-'.$id, 'partner_source_id' => '100', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-31', 'currency' => 'BAM', 'gross_amount' => $gross]];
    }

    public function test_four_decimals_from_erp_are_not_thousands(): void
    {
        $this->ingest([$this->out('1', '1170.0000', ['net_amount' => '1000.0000', 'tax_amount' => '170.0000'])]);

        $invoice = Invoice::first();
        $this->assertSame(['1170.0000', '1000.0000', '170.0000'], [$invoice->gross_amount, $invoice->net_amount, $invoice->tax_amount]);
    }

    public function test_repair_restores_amounts_multiplied_by_ten_thousand_once(): void
    {
        $return = ['type' => 'credit_note', 'related_source_id' => '1', 'net_amount' => '-100.0000', 'tax_amount' => '-17.0000'];
        $this->ingest([$this->out('1', '1170.0000', ['net_amount' => '1000.0000', 'tax_amount' => '170.0000']), $this->out('2', '-117.0000', $return), $this->out('3', '55.5500')]);
        \Illuminate\Support\Facades\DB::table('invoices')->whereIn('erp_source_id', ['1', '2'])->update(['gross_amount' => \Illuminate\Support\Facades\DB::raw('gross_amount * 10000'), 'net_amount' => \Illuminate\Support\Facades\DB::raw('net_amount * 10000'), 'tax_amount' => \Illuminate\Support\Facades\DB::raw('tax_amount * 10000')]);
        \Illuminate\Support\Facades\DB::table('allocations')->update(['amount' => \Illuminate\Support\Facades\DB::raw('amount * 10000')]);

        $this->artisan('erp:repair-amounts')->assertSuccessful();
        $this->assertSame('11700000.0000', Invoice::where('erp_source_id', '1')->first()->gross_amount, 'bez --apply se ništa ne mijenja');
        $this->artisan('erp:repair-amounts', ['--apply' => true])->assertSuccessful();
        $this->artisan('erp:repair-amounts', ['--apply' => true])->assertSuccessful();

        $invoice = Invoice::where('erp_source_id', '1')->first();
        $credit = Invoice::where('erp_source_id', '2')->first();
        $this->assertSame(['1170.0000', '1000.0000', '170.0000'], [$invoice->gross_amount, $invoice->net_amount, $invoice->tax_amount]);
        $this->assertSame(['117.0000', '100.0000'], [$credit->gross_amount, $credit->net_amount]);
        $this->assertSame('1053.0000', \App\Domain\Invoices\OpenAmount::of($invoice));
        $this->assertSame('0.0000', \App\Domain\Invoices\OpenAmount::unusedCredit($credit));
        $this->assertSame('55.5500', Invoice::where('erp_source_id', '3')->first()->gross_amount);
    }

    public function test_return_from_erp_reduces_its_invoice_in_either_order(): void
    {
        $return = ['type' => 'credit_note', 'related_source_id' => '1', 'net_amount' => '-100.00', 'tax_amount' => '-17.00'];
        $this->ingest([$this->out('1', '1170.00')]);
        $this->ingest([$this->out('2', '-117.00', $return)], 2);
        $this->ingest([$this->out('2', '-117.00', $return + ['payment_method' => '2'])], 3); // nova verzija istog povrata: ne umanjuje dvaput

        $invoice = Invoice::where('erp_source_id', '1')->first();
        $credit = Invoice::where('erp_source_id', '2')->first();
        $this->assertSame(['credit_note', '117.0000', '100.0000'], [$credit->type, $credit->gross_amount, $credit->net_amount]);
        $this->assertSame('1053.0000', \App\Domain\Invoices\OpenAmount::of($invoice));
        $this->assertSame('0.0000', \App\Domain\Invoices\OpenAmount::of($credit), 'odobrenje nije dug kupca');
        $this->assertSame('0.0000', \App\Domain\Invoices\OpenAmount::unusedCredit($credit));
        $this->assertSame(0, ErpDiscrepancy::count());

        // Povrat stigao prije svoje fakture
        $this->ingest([$this->out('4', '-50.00', ['related_source_id' => '3'] + $return)], 4);
        $this->ingest([$this->out('3', '200.00')], 5);
        $this->assertSame('150.0000', \App\Domain\Invoices\OpenAmount::of(Invoice::where('erp_source_id', '3')->first()));
    }

    public function test_credit_note_is_not_an_expected_inflow_or_debt(): void
    {
        $this->ingest([$this->out('1', '1170.00'), $this->out('9', '-300.00', ['type' => 'credit_note'])]);
        app(\App\Domain\Treasury\PlanEventSync::class)->sync($this->org, \Illuminate\Support\Carbon::parse('2026-12-16'));

        $this->assertSame(1, \App\Models\PlanEvent::count());
        $credit = Invoice::where('erp_source_id', '9')->first();
        $this->assertSame('300.0000', \App\Domain\Invoices\OpenAmount::unusedCredit($credit));
        $items = collect(app(\App\Domain\Controls\ControlsService::class)->collect($this->org, \Illuminate\Support\Carbon::parse('2026-12-16'))['items']);
        $this->assertCount(1, $items->where('code', 'credit_unused'));
    }

    public function test_two_erp_partners_with_same_tax_id_share_one_partner(): void
    {
        $partner = fn (string $id, string $name, ?string $jib) => ['entity' => 'partner', 'source_id' => $id, 'payload' => array_filter(['name' => $name, 'tax_id' => $jib, 'is_customer' => 1])];
        $this->ingest([$partner('201', 'Firma A', '4602222222222'), $partner('202', 'Firma A PJ 2', '4602222222222'), $partner('203', 'Salon', '0'), $partner('204', 'Salon', '0')]);
        $this->ingest([$partner('202', 'Firma A PJ dva', '4602222222222')], 2);

        $this->assertSame(1, Partner::where('tax_id', '4602222222222')->count());
        $this->assertSame(['Firma A', '201'], [Partner::where('tax_id', '4602222222222')->value('name'), Partner::where('tax_id', '4602222222222')->value('erp_source_id')]);
        $this->assertSame(2, Partner::where('name', 'Salon')->whereNull('tax_id')->count(), 'isti naziv bez JIB-a se ne spaja');

        $this->ingest([$this->out('1', '10.00', ['partner_source_id' => '201']), $this->out('2', '20.00', ['partner_source_id' => '202'])], 3);
        $this->assertSame(1, Invoice::distinct()->count('partner_id'));
        $this->assertSame(2, Invoice::count());
    }

    private function fullList(array $ids, int $seq, string $entity = 'invoice_out'): array
    {
        return app(PackageIngest::class)->ingest($this->source->fresh(), ['source' => 'pantheon', 'package_id' => 'p-'.$seq, 'sequence' => $seq, 'records' => [], 'full_list' => ['entity' => $entity, 'ids' => $ids]]);
    }

    private function erpControls(): \Illuminate\Support\Collection
    {
        return collect(app(\App\Domain\Controls\ControlsService::class)->collect($this->org, \Illuminate\Support\Carbon::parse('2026-12-16'))['items']);
    }

    public function test_invoice_deleted_in_erp_is_flagged_and_clears_when_it_returns(): void
    {
        $this->ingest([$this->out('1', '10.00'), $this->out('2', '20.00')]);
        Invoice::create(['organization_id' => $this->org->id, 'partner_id' => $this->partner->id, 'direction' => 'receivable', 'type' => 'invoice', 'number' => 'R-1', 'normalized_number' => 'R1', 'fiscal_year' => 2026, 'currency' => 'BAM', 'gross_amount' => '5', 'status' => 'approved', 'version' => 1, 'lock_version' => 1]);

        $this->fullList(['1'], 2);
        $this->fullList(['1'], 3); // ponovljen spisak ne prijavljuje dvaput
        $gone = Invoice::where('erp_source_id', '2')->first();
        $this->assertSame([$gone->id], ErpDiscrepancy::where('field', 'missing')->where('status', 'open')->pluck('subject_id')->all());
        $this->assertSame('approved', $gone->status, 'ništa se ne stornira samo');
        $this->assertCount(1, $this->erpControls()->where('code', 'erp_deleted'));

        $this->fullList(['1', '2'], 4);
        $this->assertSame(0, ErpDiscrepancy::where('status', 'open')->count());
        $this->assertCount(0, $this->erpControls()->where('code', 'erp_deleted'));
    }

    public function test_wrong_or_stale_list_does_not_flag_invoices(): void
    {
        $this->ingest(array_map(fn ($i) => $this->out((string) $i, '10.00'), range(1, 8)));
        $this->fullList([], 2);
        $this->assertSame(0, ErpDiscrepancy::count());
        $this->assertDatabaseHas('integration_health', ['integration' => 'erp_pantheon_spisak', 'status' => 'warning']);

        $this->ingest([$this->out('9', '10.00')], 5);
        $this->fullList(array_map('strval', range(1, 8)), 4); // stariji spisak stigao kasnije
        $this->assertSame(0, ErpDiscrepancy::count());

        $this->fullList(array_map('strval', range(1, 10)), 6); // 10 nikad nije stigla
        $this->assertStringContainsString('1 faktura', \App\Models\IntegrationHealth::where('integration', 'erp_pantheon_spisak')->value('message'));

        $this->expectException(\App\Domain\Erp\InvalidPackage::class);
        $this->fullList(['1'], 7, 'partner');
    }

    public function test_person_cancels_deleted_invoice_and_its_payment_is_free_again(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $user = User::create(['name' => 'Direktor', 'email' => 'd@test.local', 'password' => 'x', 'organization_id' => $this->org->id]);
        $user->assignRole('direktor');
        $this->ingest([$this->out('1', '100.00'), $this->out('2', '-30.00', ['type' => 'credit_note', 'related_source_id' => '1'])]);
        $invoice = Invoice::where('erp_source_id', '1')->first();
        app(AllocationService::class)->cash($invoice, '70.00', $user, 'BL-1');

        $this->actingAs($user)->post(route('invoices.cancel', $invoice), ['reason' => 'x'])->assertSessionHas('error');
        $this->assertSame('paid', $invoice->fresh()->status);

        $this->fullList(['2'], 2);
        $this->actingAs($user)->get(route('invoices.show', $invoice))->assertOk()->assertSee('Storniraj');
        $this->actingAs($user)->post(route('invoices.cancel', $invoice), ['reason' => 'obrisana'])->assertSessionHas('status');

        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertSame('0.0000', \App\Domain\Invoices\OpenAmount::paid($invoice->fresh()));
        $this->assertSame('30.0000', \App\Domain\Invoices\OpenAmount::unusedCredit(Invoice::where('erp_source_id', '2')->first()));
        $this->assertSame(0, ErpDiscrepancy::where('status', 'open')->count());

        // Ponovo unesena pod istim brojem, novim ID-em: nova verzija, stornirana ostaje
        $this->ingest([$this->out('7', '90.00', ['number' => '26-3000-1'])], 3);
        $this->assertSame(['cancelled', 'approved'], Invoice::where('normalized_number', $invoice->normalized_number)->orderBy('version')->pluck('status')->all());
    }

    public function test_reentered_invoice_with_same_number_is_relinked_not_duplicated(): void
    {
        $this->ingest([$this->out('1', '100.00')]);
        $this->ingest([$this->out('5', '120.00', ['number' => '26-3000-1'])], 2);

        $this->assertSame(1, Invoice::count());
        $this->assertSame('5', Invoice::first()->erp_source_id);
        $this->assertDatabaseHas('erp_discrepancies', ['field' => 'gross_amount', 'erp_value' => '120.00']);
    }

    public function test_invoice_waiting_for_partner_is_visible_in_controls(): void
    {
        $this->ingest([$this->out('1', '10.00', ['partner_source_id' => '999'])]);
        $this->assertStringContainsString('26-3000-1', $this->erpControls()->firstWhere('code', 'erp_pending')->message);
    }

    public function test_agreed_customer_term_applies_only_when_document_has_same_day_due_date(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $user = User::create(['name' => 'Direktor', 'email' => 'd@test.local', 'password' => 'x', 'organization_id' => $this->org->id]);
        $user->assignRole('direktor');
        $sameDay = ['due_date' => '2026-12-01'];
        $this->ingest([$this->out('1', '10.00', $sameDay), $this->out('2', '20.00', ['due_date' => '2026-12-11'])]);
        $due = fn (string $id) => Invoice::where('erp_source_id', $id)->first()->due_date->toDateString();
        $this->assertSame('2026-12-01', $due('1'), 'avans: dospijeva odmah');

        $this->actingAs($user)->post(route('receivables.limit', $this->partner), ['payment_terms_days' => 60])->assertSessionHas('status');
        $this->assertSame(['2027-01-30', '2026-12-11'], [$due('1'), $due('2')]);

        $this->ingest([$this->out('3', '30.00', $sameDay), $this->out('1', '10.00', $sameDay + ['payment_method' => '2'])], 2);
        $this->assertSame('2027-01-30', $due('3'));
        $this->assertSame(0, ErpDiscrepancy::count(), 'dogovoreni rok nije razlika prema ERP-u');

        $this->actingAs($user)->post(route('receivables.limit', $this->partner), ['payment_terms_days' => '']);
        $this->assertSame(['2026-12-01', '2026-12-11', '2026-12-01'], [$due('1'), $due('2'), $due('3')]);
    }

    public function test_proforma_number_sent_later_is_added_to_existing_invoice_and_never_erased(): void
    {
        $row = ['number' => '26-3000-000122', 'partner_source_id' => '100', 'issue_date' => '2026-12-02', 'due_date' => '2026-12-20', 'currency' => 'BAM', 'gross_amount' => '500.00'];
        $this->ingest([['entity' => 'invoice_out', 'source_id' => 'IZ-9', 'payload' => $row]]);
        $this->assertNull(Invoice::first()->order_reference);

        $this->ingest([['entity' => 'invoice_out', 'source_id' => 'IZ-9', 'payload' => $row + ['order_reference' => '26-0101-000562']]], 2);
        $this->assertSame('26-0101-000562', Invoice::first()->order_reference);

        $this->ingest([['entity' => 'invoice_out', 'source_id' => 'IZ-9', 'payload' => $row + ['order_reference' => null]]], 3);
        $this->assertSame('26-0101-000562', Invoice::first()->order_reference);
        $this->assertSame([1, 0], [Invoice::count(), ErpDiscrepancy::count()]);
    }
}
