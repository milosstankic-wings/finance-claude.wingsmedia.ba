<?php

namespace Tests\Feature\Invoices;

use App\Domain\Invoices\DuplicateDetector;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\InvoiceStatus;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DuplicateDetectorTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    private InvoiceService $service;

    private DuplicateDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
        $this->service = app(InvoiceService::class);
        $this->detector = app(DuplicateDetector::class);
    }

    /** Codex test 1: fotografija i PDF iste fakture daju jednu obavezu. */
    public function test_isti_broj_u_drugom_zapisu_je_blokirajuci_duplikat(): void
    {
        $this->service->create($this->invoiceData(['number' => '26 3000 000125', 'gross_amount' => '405.54']), $this->ena);
        $result = $this->detector->check($this->invoiceData(['number' => '26-3000-125', 'gross_amount' => '405.54']));
        $this->assertTrue($result->isBlocking());
        $this->assertSame('Isti dobavljač, broj, poslovna godina i tip dokumenta.', $result->all()[0]['reason']);

        // i baza odbija isti ključ (org, partner, broj, godina, tip, verzija)
        $this->expectException(QueryException::class);
        $this->service->create($this->invoiceData(['number' => '26/3000/000125', 'gross_amount' => '405.54']), $this->ena);
    }

    public function test_slican_iznos_i_datum_je_moguci_duplikat_bez_automatskog_spajanja(): void
    {
        $this->service->create($this->invoiceData(['number' => 'A-1', 'gross_amount' => '1980.00']), $this->ena);
        $result = $this->detector->check($this->invoiceData(['number' => 'A-2', 'gross_amount' => '1985.00', 'issue_date' => now()->addDays(3)->toDateString()]));
        $this->assertFalse($result->isBlocking());
        $this->assertTrue($result->hasPossible());
        $this->assertStringContainsString('ne spaja se automatski', $result->all()[0]['reason']);
    }

    public function test_isti_iznos_daleko_u_vremenu_nije_duplikat(): void
    {
        $this->service->create($this->invoiceData(['number' => 'B-1', 'gross_amount' => '2400.00', 'issue_date' => now()->subDays(60)->toDateString()]), $this->ena);
        $result = $this->detector->check($this->invoiceData(['number' => 'B-2', 'gross_amount' => '2400.00']));
        $this->assertTrue($result->isClean(), 'Najam se ponavlja mjesečno: isti iznos nije dokaz duplikata');
    }

    public function test_ista_narudzba_i_iznos_je_moguci_duplikat_i_kad_datum_odstupa(): void
    {
        $this->service->create($this->invoiceData(['number' => 'C-1', 'gross_amount' => '500.00', 'order_reference' => 'PO-9', 'issue_date' => now()->subDays(40)->toDateString()]), $this->ena);
        $result = $this->detector->check($this->invoiceData(['number' => 'C-2', 'gross_amount' => '500.00', 'order_reference' => 'PO-9']));
        $this->assertTrue($result->hasPossible());
    }

    public function test_duplikat_i_stornirane_se_ne_racunaju_i_oznacavanje_duplikata(): void
    {
        $orig = $this->service->create($this->invoiceData(['number' => 'D-1']), $this->ena);
        $dup = $this->service->create($this->invoiceData(['number' => 'D-1b']), $this->ena);
        $this->service->markDuplicate($dup, $this->ena, $orig);
        $this->assertSame(InvoiceStatus::DUPLICATE, $dup->fresh()->status);
        $this->assertFalse($this->detector->check($this->invoiceData(['number' => 'D-1b', 'gross_amount' => '5.00']))->isBlocking());
    }

    public function test_druga_poslovna_godina_nije_duplikat(): void
    {
        $this->service->create($this->invoiceData(['number' => 'E-1', 'issue_date' => '2025-03-01']), $this->ena);
        $this->assertFalse($this->detector->check($this->invoiceData(['number' => 'E-1', 'issue_date' => '2026-03-01', 'gross_amount' => '77.00']))->isBlocking());
    }
}
