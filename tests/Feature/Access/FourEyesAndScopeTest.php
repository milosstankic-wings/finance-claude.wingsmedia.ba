<?php

namespace Tests\Feature\Access;

use App\Domain\Access\Scope;
use App\Domain\Invoices\InvoiceService;
use App\Models\Invoice;
use App\Models\PlanEvent;
use App\Models\Scenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Invoices\InvoiceTestHelpers;
use Tests\TestCase;

/** Codex test 8: Ena ne može odobriti svoj unos; marketing ne vidi plate ni preko direktnog linka, pretrage ili izvoza. */
class FourEyesAndScopeTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
    }

    public function test_ena_ne_moze_odobriti_svoj_unos_a_direktor_moze(): void
    {
        $service = app(InvoiceService::class);
        $inv = $service->create($this->invoiceData(), $this->ena);
        $inv = $service->submitForApproval($service->verify($inv, $this->ena), $this->ena);

        $this->assertFalse(Gate::forUser($this->ena)->allows('approve', $inv));
        $this->assertTrue(Gate::forUser($this->milos)->allows('approve', $inv));
        $this->assertTrue(Gate::forUser($this->ena)->allows('verify', $inv));
        $this->assertFalse(Gate::forUser($this->marketing)->allows('view', $inv));
    }

    public function test_marketing_ne_vidi_plate_ni_preko_linka_pretrage_ili_izvoza(): void
    {
        $scenario = Scenario::create(['organization_id' => $this->org->id, 'code' => 'expected', 'name' => 'Očekivani']);
        $payroll = PlanEvent::create(['organization_id' => $this->org->id, 'scenario_id' => $scenario->id, 'kind' => 'payroll', 'title' => 'Plate decembar',
            'amount' => '-25000.00', 'currency' => 'BAM', 'expected_on' => now()->addDays(5)->toDateString()]);
        $rent = PlanEvent::create(['organization_id' => $this->org->id, 'kind' => 'rent', 'title' => 'Najam', 'amount' => '-2400.00', 'currency' => 'BAM', 'expected_on' => now()->addDays(5)->toDateString()]);
        $owner = PlanEvent::create(['organization_id' => $this->org->id, 'kind' => 'owner', 'title' => 'Isplata vlasniku', 'amount' => '-5000.00', 'currency' => 'BAM', 'expected_on' => now()->addDays(9)->toDateString()]);

        // direktan link
        $this->assertFalse(Gate::forUser($this->marketing)->allows('view', $payroll));
        $this->assertFalse(Gate::forUser($this->marketing)->allows('view', $rent), 'Marketing nema pravo na plan uopšte');
        $this->assertFalse(Gate::forUser($this->ena)->allows('view', $payroll), 'Administracija ne vidi plate');
        $this->assertTrue(Gate::forUser($this->ena)->allows('view', $rent));
        $this->assertTrue(Gate::forUser($this->milos)->allows('view', $payroll));
        $this->assertFalse(Gate::forUser($this->knjigovodja)->allows('view', $payroll), 'Knjigovođa ima pravo na plate, ali ne na plan plaćanja');

        // pretraga / lista: isti opseg
        $marketingScope = Scope::forUser($this->marketing);
        $this->assertSame(0, $marketingScope->applyToPlanEvents(PlanEvent::query())->count());
        $enaScope = Scope::forUser($this->ena);
        $this->assertSame([$rent->id], $enaScope->applyToPlanEvents(PlanEvent::query())->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(3, Scope::forUser($this->milos)->applyToPlanEvents(PlanEvent::query())->count());
        $this->assertFalse($enaScope->canSeePlanKind('owner'));

        // izvoz
        $this->assertFalse(Gate::forUser($this->ena)->allows('export', $payroll));
        $this->assertTrue(Gate::forUser($this->milos)->allows('export', $payroll));
        $this->assertTrue(Gate::forUser($this->milos)->allows('export', $owner));
    }

    public function test_veleprodaja_vidi_samo_svoje_kupce_i_ne_vidi_ulazne(): void
    {
        $service = app(InvoiceService::class);
        $mine = $this->partner('Moj kupac', 'K1', 'BAM', ['is_customer' => true, 'owner_user_id' => $this->marko->id]);
        $other = $this->partner('Tuđi kupac', 'K2', 'BAM', ['is_customer' => true]);
        $a = $service->create($this->invoiceData(['partner_id' => $mine->id, 'direction' => 'receivable', 'number' => 'R-1', 'currency' => 'BAM']), $this->ena);
        $b = $service->create($this->invoiceData(['partner_id' => $other->id, 'direction' => 'receivable', 'number' => 'R-2', 'currency' => 'BAM']), $this->ena);
        $c = $service->create($this->invoiceData(['partner_id' => $mine->id, 'direction' => 'payable', 'number' => 'P-1', 'currency' => 'BAM']), $this->ena);

        $this->assertTrue(Gate::forUser($this->marko)->allows('view', $a));
        $this->assertFalse(Gate::forUser($this->marko)->allows('view', $b));
        $this->assertFalse(Gate::forUser($this->marko)->allows('view', $c));

        $scope = Scope::forUser($this->marko);
        $this->assertSame([$a->id], $scope->applyToInvoices(Invoice::query())->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(0, Scope::forUser($this->marketing)->applyToInvoices(Invoice::query())->count());
        $this->assertSame(3, Scope::forUser($this->milos)->applyToInvoices(Invoice::query())->count());
        $this->assertFalse($scope->canSeeBank);
        $this->assertFalse($scope->canSeePayroll);
    }

    public function test_neaktivan_korisnik_ne_vidi_nista(): void
    {
        $this->milos->update(['is_active' => false]);
        $scope = Scope::forUser($this->milos->fresh());
        $this->assertFalse($scope->allInvoices);
        $this->assertSame(0, $scope->applyToInvoices(Invoice::query())->count());
    }
}
