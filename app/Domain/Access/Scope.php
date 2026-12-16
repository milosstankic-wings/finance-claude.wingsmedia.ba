<?php

namespace App\Domain\Access;

use App\Models\Partner;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Opseg vidljivosti po korisniku: isti filteri za UI, API, izvoz, pretragu i kasniji MCP (codex 3).
 * Podrazumijevano zabrani: ko nema pravo, vidi prazan skup.
 */
final class Scope
{
    public const SENSITIVE_PLAN_KINDS_PAYROLL = ['payroll'];
    public const SENSITIVE_PLAN_KINDS_OWNER = ['owner'];

    /**
     * @param  list<int>|null  $partnerIds  null = svi partneri; [] = nijedan
     * @param  list<string>|null  $brands  null = svi brendovi; [] = nijedan
     */
    private function __construct(
        public readonly bool $allInvoices,
        public readonly ?array $partnerIds,
        public readonly ?array $brands,
        public readonly bool $canSeePayroll,
        public readonly bool $canSeeOwnerFlows,
        public readonly bool $canSeePrivateTransactions,
        public readonly bool $canSeeBank,
        public readonly bool $canSeeDocuments,
        public readonly bool $canSeePlan,
        public readonly bool $canExportSensitive,
    ) {}

    public static function forUser(User $user): self
    {
        if ($user->is_active === false || $user->is_active === 0 || $user->is_active === '0') {
            return self::none();
        }
        $allInvoices = $user->can(Permissions::INVOICES_VIEW) || $user->can(Permissions::RECEIVABLES_VIEW_ALL);
        $partnerIds = null;
        if (! $allInvoices) {
            $partnerIds = $user->can(Permissions::RECEIVABLES_VIEW_ASSIGNED)
                ? Partner::query()->where('owner_user_id', $user->id)->pluck('id')->map(fn ($id) => (int) $id)->all()
                : [];
        }
        // Brendovi po odobrenju (marketing): dodjela brendova dolazi u fazi 2; do tada marketing bez dodjele ne vidi nijedan brend.
        $brands = $user->can(Permissions::INVOICES_VIEW) ? null : ($user->can(Permissions::MARKETING_VIEW) ? [] : []);

        return new self(
            allInvoices: $allInvoices,
            partnerIds: $partnerIds,
            brands: $brands,
            canSeePayroll: $user->can(Permissions::PAYROLL_VIEW),
            canSeeOwnerFlows: $user->can(Permissions::OWNER_FLOWS_VIEW),
            canSeePrivateTransactions: $user->can(Permissions::PRIVATE_TRANSACTIONS_VIEW),
            canSeeBank: $user->can(Permissions::BANK_VIEW),
            canSeeDocuments: $user->can(Permissions::DOCUMENTS_VIEW),
            canSeePlan: $user->can(Permissions::PLAN_VIEW),
            canExportSensitive: $user->can(Permissions::EXPORT_SENSITIVE),
        );
    }

    public static function none(): self
    {
        return new self(false, [], [], false, false, false, false, false, false, false);
    }

    /** Puni opseg za sistemske poslove (kontrole, raspored); nikad za zahtjev korisnika. */
    public static function all(): self
    {
        return new self(true, null, null, true, true, true, true, true, true, true);
    }

    /** Filter za upit nad fakturama. Bez prava: prazan skup, nikad sve. */
    public function applyToInvoices(Builder $query): Builder
    {
        if ($this->allInvoices) {
            return $query;
        }
        if ($this->partnerIds === [] || $this->partnerIds === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('partner_id', $this->partnerIds)->where('direction', 'receivable');
    }

    /** Filter za događaje plana: plate i vlasnički tokovi samo uz posebno pravo. */
    public function applyToPlanEvents(Builder $query): Builder
    {
        if (! $this->canSeePlan) {
            return $query->whereRaw('1 = 0');
        }
        $hidden = [];
        if (! $this->canSeePayroll) {
            $hidden = [...$hidden, ...self::SENSITIVE_PLAN_KINDS_PAYROLL];
        }
        if (! $this->canSeeOwnerFlows) {
            $hidden = [...$hidden, ...self::SENSITIVE_PLAN_KINDS_OWNER];
        }

        return $hidden === [] ? $query : $query->whereNotIn('kind', $hidden);
    }

    /** Da li korisnik smije vidjeti događaj plana date vrste (za direktan link, pretragu, izvoz, AI). */
    public function canSeePlanKind(string $kind): bool
    {
        if (! $this->canSeePlan) {
            return false;
        }
        if (in_array($kind, self::SENSITIVE_PLAN_KINDS_PAYROLL, true)) {
            return $this->canSeePayroll;
        }
        if (in_array($kind, self::SENSITIVE_PLAN_KINDS_OWNER, true)) {
            return $this->canSeeOwnerFlows;
        }

        return true;
    }

    public function canSeePartner(int $partnerId): bool
    {
        return $this->allInvoices || ($this->partnerIds !== null && in_array($partnerId, $this->partnerIds, true));
    }

    /** @return array<string, mixed> za API/MCP odgovor: šta je ograničeno */
    public function describe(): array
    {
        return [
            'all_invoices' => $this->allInvoices,
            'partner_ids' => $this->partnerIds,
            'brands' => $this->brands,
            'payroll' => $this->canSeePayroll,
            'owner_flows' => $this->canSeeOwnerFlows,
            'bank' => $this->canSeeBank,
            'documents' => $this->canSeeDocuments,
            'plan' => $this->canSeePlan,
            'export_sensitive' => $this->canExportSensitive,
        ];
    }
}
