<?php

namespace App\Domain\Partners;

use App\Domain\Audit\Audit;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\PartnerBankAccount;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Partneri i verzije njihovih računa. Novi račun uz postojeći provjereni ostaje neprovjeren dok ga ne potvrdi druga osoba.
 */
class PartnerService
{
    public function __construct(private readonly Audit $audit) {}

    public static function normalizeName(string $name): string
    {
        return (string) Str::of($name)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish();
    }

    /**
     * Pronalazi po JIB-u, zatim PDV broju, zatim normalizovanom nazivu; inače pravi novog.
     *
     * @param  array<string, mixed>  $data  name, tax_id?, vat_id?, country?, address?, email?, is_supplier?, is_customer?, default_currency?
     */
    public function findOrCreate(Organization $organization, array $data, ?User $by = null): Partner
    {
        $query = Partner::query()->where('organization_id', $organization->id);
        $partner = null;
        if (! empty($data['tax_id'])) {
            $partner = (clone $query)->where('tax_id', $data['tax_id'])->first();
        }
        if ($partner === null && ! empty($data['vat_id'])) {
            $partner = (clone $query)->where('vat_id', $data['vat_id'])->first();
        }
        if ($partner === null && ! empty($data['name'])) {
            $partner = (clone $query)->where('normalized_name', self::normalizeName($data['name']))->first();
        }
        if ($partner !== null) {
            $changes = [];
            foreach (['is_supplier', 'is_customer'] as $flag) {
                if (! empty($data[$flag]) && ! $partner->{$flag}) {
                    $changes[$flag] = true;
                }
            }
            if ($changes !== []) {
                $partner->fill($changes)->save();
            }

            return $partner;
        }
        if (empty($data['name'])) {
            throw new InvoiceRuleViolation('Partner bez naziva se ne može napraviti.');
        }
        $partner = Partner::create(array_merge($data, [
            'organization_id' => $organization->id,
            'normalized_name' => self::normalizeName($data['name']),
        ]));
        $this->audit->record('partner.created', $partner, null, $partner->only(['name', 'tax_id', 'vat_id']), null, $by?->id);

        return $partner;
    }

    /**
     * Registruje račun partnera. Isti IBAN vraća postojeći. Ako partner već ima provjeren račun, novi je neprovjeren
     * i stari ostaje važeći do nezavisne provjere (codex 4.1.5).
     */
    public function registerBankAccount(Partner $partner, ?string $iban, ?User $by = null, array $extra = []): PartnerBankAccount
    {
        $iban = PartnerBankAccount::normalizeIban($iban);
        $accountNumber = isset($extra['account_number']) ? preg_replace('/\s+/', '', $extra['account_number']) : null;
        if ($iban === null && $accountNumber === null) {
            throw new InvoiceRuleViolation('Račun partnera traži IBAN ili broj računa.');
        }
        $existing = PartnerBankAccount::query()->where('partner_id', $partner->id)
            ->when($iban, fn ($q) => $q->where('iban', $iban), fn ($q) => $q->where('account_number', $accountNumber))
            ->whereIn('status', [PartnerBankAccount::STATUS_VERIFIED, PartnerBankAccount::STATUS_UNVERIFIED])
            ->first();
        if ($existing) {
            return $existing;
        }
        $version = (int) PartnerBankAccount::query()->where('partner_id', $partner->id)->max('version') + 1;
        $account = PartnerBankAccount::create([
            'partner_id' => $partner->id, 'iban' => $iban, 'account_number' => $accountNumber,
            'bank_name' => $extra['bank_name'] ?? null, 'currency' => $extra['currency'] ?? $partner->default_currency,
            'status' => PartnerBankAccount::STATUS_UNVERIFIED, 'version' => $version,
            'source_document_id' => $extra['source_document_id'] ?? null, 'entered_by' => $by?->id,
        ]);
        $this->audit->record('partner.bank_account.registered', $account, null, $account->only(['iban', 'account_number', 'status', 'version']), null, $by?->id);

        return $account;
    }

    /** Nezavisna provjera: verifikator nije osoba koja je unijela račun. */
    public function verifyBankAccount(PartnerBankAccount $account, User $by, ?string $reason = null): PartnerBankAccount
    {
        if ($account->entered_by !== null && $account->entered_by === $by->id) {
            throw new InvoiceRuleViolation('Račun mora provjeriti druga osoba, ne ona koja ga je unijela.');
        }
        if ($account->status === PartnerBankAccount::STATUS_VERIFIED) {
            return $account;
        }
        $old = $account->only(['status']);
        $account->fill(['status' => PartnerBankAccount::STATUS_VERIFIED, 'verified_by' => $by->id, 'verified_at' => now()])->save();
        $this->audit->record('partner.bank_account.verified', $account, $old, $account->only(['status', 'verified_by']), $reason, $by->id);

        return $account;
    }

    /** Stari račun se povlači tek izričito, nakon što je novi provjeren. */
    public function retireBankAccount(PartnerBankAccount $account, User $by, string $reason): PartnerBankAccount
    {
        $old = $account->only(['status']);
        $account->fill(['status' => PartnerBankAccount::STATUS_REPLACED])->save();
        $this->audit->record('partner.bank_account.replaced', $account, $old, $account->only(['status']), $reason, $by->id);

        return $account;
    }

    public function rejectBankAccount(PartnerBankAccount $account, User $by, string $reason): PartnerBankAccount
    {
        $old = $account->only(['status']);
        $account->fill(['status' => PartnerBankAccount::STATUS_REJECTED])->save();
        $this->audit->record('partner.bank_account.rejected', $account, $old, $account->only(['status']), $reason, $by->id);

        return $account;
    }
}
