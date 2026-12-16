<?php

namespace Tests\Feature\Invoices;

use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Partners\PartnerService;
use App\Models\Partner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartnerServiceTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private PartnerService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        $this->service = app(PartnerService::class);
    }

    public function test_pronalazi_po_jib_pdv_i_nazivu_inace_pravi(): void
    {
        $byTax = $this->service->findOrCreate($this->org, ['name' => 'VESNA d.o.o.', 'tax_id' => 'SI99999999']);
        $this->assertSame($this->supplier->id, $byTax->id);

        $byName = $this->service->findOrCreate($this->org, ['name' => 'Vesna  TEST']);
        $this->assertSame($this->supplier->id, $byName->id);

        $new = $this->service->findOrCreate($this->org, ['name' => 'Čarape Šabac', 'tax_id' => 'RS1', 'is_customer' => true], $this->ena);
        $this->assertSame('carape sabac', $new->normalized_name);
        $this->assertSame(2, Partner::count());
        $this->assertSame($new->id, $this->service->findOrCreate($this->org, ['name' => 'Carape Sabac'])->id);
    }

    public function test_novi_racun_uz_provjereni_ostaje_neprovjeren_a_stari_vazi(): void
    {
        $old = $this->service->registerBankAccount($this->supplier, 'si56 0000 0000 0000 001', $this->ena);
        $this->assertSame('SI56000000000000001', $old->iban);
        $this->assertSame('unverified', $old->status);
        $this->service->verifyBankAccount($old, $this->milos);
        $this->assertSame('verified', $old->fresh()->status);

        $new = $this->service->registerBankAccount($this->supplier, 'SI56 1111 1111 1111 111', $this->ena);
        $this->assertSame('unverified', $new->status);
        $this->assertSame(2, $new->version);
        $this->assertSame('verified', $old->fresh()->status);

        $same = $this->service->registerBankAccount($this->supplier, 'SI56 1111 1111 1111 111', $this->ena);
        $this->assertSame($new->id, $same->id);
    }

    public function test_racun_ne_moze_provjeriti_osoba_koja_ga_je_unijela(): void
    {
        $acc = $this->service->registerBankAccount($this->supplier, 'SI56 2222 2222 2222 222', $this->ena);
        $this->expectException(InvoiceRuleViolation::class);
        $this->service->verifyBankAccount($acc, $this->ena);
    }
}
