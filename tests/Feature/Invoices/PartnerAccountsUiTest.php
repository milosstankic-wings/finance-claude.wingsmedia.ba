<?php

namespace Tests\Feature\Invoices;

use App\Models\AuditLog;
use App\Models\PartnerBankAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Promjena računa dobavljača: unos kao nepotvrđen, potvrda druge osobe uz zabilježen način provjere, prethodni račun se povlači. */
class PartnerAccountsUiTest extends TestCase
{
    use InvoiceTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceWorld();
    }

    public function test_ena_enters_account_and_cannot_verify_it_herself(): void
    {
        $this->actingAs($this->ena)->post('/obaveze/racuni-partnera', ['partner_id' => $this->supplier->id, 'iban' => 'SI56 1234 5678 9012 345'])->assertRedirect();
        $account = PartnerBankAccount::first();
        $this->assertSame('unverified', $account->status);
        $this->assertSame('SI56123456789012345', $account->iban);

        $this->actingAs($this->ena)->post("/obaveze/racuni-partnera/{$account->id}/potvrdi", ['reason' => 'telefon'])->assertForbidden();
        $this->assertSame('unverified', $account->fresh()->status);
    }

    public function test_milos_verifies_with_reason_and_previous_account_is_retired(): void
    {
        $old = app(\App\Domain\Partners\PartnerService::class)->registerBankAccount($this->supplier, 'SI56 0000 0000 0000 001', $this->ena);
        app(\App\Domain\Partners\PartnerService::class)->verifyBankAccount($old, $this->milos, 'početni');
        $new = app(\App\Domain\Partners\PartnerService::class)->registerBankAccount($this->supplier, 'SI56 0000 0000 0000 002', $this->ena);

        $this->actingAs($this->milos)->get('/obaveze/racuni-partnera')->assertOk()->assertSee('promjena računa: provjeri drugim kanalom');
        $this->actingAs($this->milos)->post("/obaveze/racuni-partnera/{$new->id}/potvrdi", ['reason' => 'telefon, Ivana iz Vesne, 16.12.', 'retire_previous' => 1])->assertRedirect();

        $this->assertSame('verified', $new->fresh()->status);
        $this->assertSame('replaced', $old->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'partner.bank_account.verified')->where('reason', 'like', '%Ivana%')->exists());
    }

    public function test_verifier_cannot_be_the_person_who_entered(): void
    {
        $account = app(\App\Domain\Partners\PartnerService::class)->registerBankAccount($this->supplier, 'SI56 0000 0000 0000 003', $this->milos);

        $this->actingAs($this->milos)->post("/obaveze/racuni-partnera/{$account->id}/potvrdi", ['reason' => 'provjereno telefonom'])->assertSessionHas('error');
        $this->assertSame('unverified', $account->fresh()->status);
    }

    public function test_marketing_cannot_open_partner_accounts(): void
    {
        $this->actingAs($this->marketing)->get('/obaveze/racuni-partnera')->assertForbidden();
    }
}
