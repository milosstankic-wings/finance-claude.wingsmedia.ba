<?php

namespace Tests\Feature\Treasury;

use App\Domain\Treasury\PlanEventSync;
use App\Models\Allocation;
use App\Models\Invoice;
use App\Models\PlanEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PlanEventSyncTest extends TestCase
{
    use RefreshDatabase, TreasuryFixtures;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Carbon::parse('2026-12-16');
        $this->makeOrganization();
    }

    public function test_dospjelo_neplaceno_ide_u_prvi_dan_sa_kasnjenjem(): void
    {
        $partner = $this->partner();
        $this->invoice($partner, 'F-1', '1200.00', $this->today->copy()->subDays(4), 'approved');

        app(PlanEventSync::class)->sync($this->org, $this->today);

        $event = PlanEvent::sole();
        $this->assertSame('overdue', $event->status);
        $this->assertSame(4, $event->days_overdue);
        $this->assertSame($this->today->toDateString(), $event->expected_on->toDateString());
        $this->assertSame($this->today->copy()->subDays(4)->toDateString(), $event->due_on->toDateString());
        $this->assertSame('-1200.0000', $event->amount);
        $this->assertSame('confirmed', $event->certainty);
        $this->assertFalse($event->is_probable);
    }

    public function test_provjerena_a_neodobrena_faktura_je_vjerovatna_obaveza(): void
    {
        $partner = $this->partner();
        $this->invoice($partner, 'F-2', '500.00', $this->today->copy()->addDays(10), 'verified');
        $this->invoice($partner, 'F-3', '700.00', $this->today->copy()->addDays(10), 'awaiting_approval');
        $this->invoice($partner, 'F-4', '900.00', $this->today->copy()->addDays(10), 'received'); // još nije provjerena: nije u planu

        app(PlanEventSync::class)->sync($this->org, $this->today);

        $this->assertSame(2, PlanEvent::count());
        $this->assertTrue(PlanEvent::where('title', 'Faktura F-2')->sole()->is_probable);
        $this->assertSame('expected', PlanEvent::where('title', 'Faktura F-3')->sole()->certainty);
    }

    public function test_otvoreni_iznos_uzima_raspodjele_storna_i_povrate(): void
    {
        $partner = $this->partner();
        $invoice = $this->invoice($partner, 'F-5', '10000.00', $this->today->copy()->addDays(5), 'partially_paid');
        $advance = Allocation::create(['invoice_id' => $invoice->id, 'type' => 'advance_applied', 'amount' => '3000.00', 'currency' => 'BAM']);
        Allocation::create(['invoice_id' => $invoice->id, 'type' => 'payment', 'amount' => '2000.00', 'currency' => 'BAM']);

        $sync = app(PlanEventSync::class);
        $this->assertSame('5000.0000', $sync->openAmount($invoice));

        // Storno primjene avansa ponovo otvara 3.000
        Allocation::create(['invoice_id' => $invoice->id, 'type' => 'advance_applied', 'amount' => '3000.00', 'currency' => 'BAM', 'reverses_allocation_id' => $advance->id]);
        $this->assertSame('8000.0000', $sync->openAmount($invoice));

        // Povrat 500 ponovo otvara 500
        Allocation::create(['invoice_id' => $invoice->id, 'type' => 'refund', 'amount' => '500.00', 'currency' => 'BAM']);
        $this->assertSame('8500.0000', $sync->openAmount($invoice));

        $sync->sync($this->org, $this->today);
        $this->assertSame('-8500.0000', PlanEvent::sole()->amount);
    }

    public function test_ponovno_pokretanje_ne_pravi_duplikate_i_prati_promjene(): void
    {
        $partner = $this->partner();
        $invoice = $this->invoice($partner, 'F-6', '300.00', $this->today->copy()->addDays(3), 'approved');
        $sync = app(PlanEventSync::class);

        $first = $sync->sync($this->org, $this->today);
        $second = $sync->sync($this->org, $this->today);
        $this->assertSame(1, $first['created']);
        $this->assertSame(0, $second['created']);
        $this->assertSame(0, $second['updated']);
        $this->assertSame(1, PlanEvent::count());

        $invoice->update(['status' => 'paid']);
        $third = $sync->sync($this->org, $this->today);
        $this->assertSame(1, $third['realized']);
        $this->assertSame('realized', PlanEvent::sole()->status);

        $invoice2 = $this->invoice($partner, 'F-7', '300.00', $this->today->copy()->addDays(3), 'approved');
        $sync->sync($this->org, $this->today);
        $invoice2->update(['status' => 'cancelled']);
        $sync->sync($this->org, $this->today);
        $this->assertSame('cancelled', PlanEvent::where('source_id', $invoice2->id)->sole()->status);
    }

    public function test_potrazivanje_je_priliv_a_faktura_bez_roka_ide_na_danas(): void
    {
        $partner = $this->partner('Kupac');
        $this->invoice($partner, 'IF-1', '2500.00', $this->today->copy()->addDays(20), 'approved', ['direction' => 'receivable']);
        $this->invoice($partner, 'F-8', '100.00', null, 'approved');

        app(PlanEventSync::class)->sync($this->org, $this->today);

        $receivable = PlanEvent::where('kind', 'receivable')->sole();
        $this->assertSame('2500.0000', $receivable->amount);
        $this->assertFalse($receivable->is_probable);
        $undated = PlanEvent::where('title', 'Faktura F-8')->sole();
        $this->assertNull($undated->due_on);
        $this->assertSame($this->today->toDateString(), $undated->expected_on->toDateString());
    }
}
