<?php

namespace App\Domain\Access;

/**
 * Jedini izvor istine za nazive prava i uloga (codex 3). Ista pravila važe za UI, API, izvoz, pretragu i MCP.
 */
final class Permissions
{
    // Dokumenti i fakture
    public const DOCUMENTS_VIEW = 'documents.view';
    public const DOCUMENTS_UPLOAD = 'documents.upload';
    public const INVOICES_VIEW = 'invoices.view';
    public const INVOICES_ENTER = 'invoices.enter';
    public const INVOICES_VERIFY = 'invoices.verify';
    public const INVOICES_APPROVE = 'invoices.approve';
    public const PAYMENTS_PREPARE = 'payments.prepare';
    public const PAYMENTS_EXPORT = 'payments.export';

    // Banke
    public const BANK_VIEW = 'bank.view';
    public const BANK_IMPORT = 'bank.import';
    public const BANK_RECONCILE = 'bank.reconcile';
    public const CREDIT_VIEW = 'credit.view';

    // Osjetljivo
    public const PAYROLL_VIEW = 'payroll.view';
    public const OWNER_FLOWS_VIEW = 'owner_flows.view';
    public const PRIVATE_TRANSACTIONS_VIEW = 'private_transactions.view';
    public const EXPORT_SENSITIVE = 'export.sensitive';

    // Plan i scenariji
    public const PLAN_VIEW = 'plan.view';
    public const PLAN_EDIT = 'plan.edit';
    public const SCENARIOS_MANAGE = 'scenarios.manage';
    public const LIMITS_MANAGE = 'limits.manage';

    // Naplata, nabavka, marketing
    public const RECEIVABLES_VIEW_ASSIGNED = 'receivables.view_assigned';
    public const RECEIVABLES_VIEW_ALL = 'receivables.view_all';
    public const RECEIVABLES_PROMISES = 'receivables.promises';
    public const PURCHASING_VIEW = 'purchasing.view';
    public const PURCHASING_EDIT = 'purchasing.edit';
    public const INVENTORY_VIEW = 'inventory.view';

    public const INVENTORY_EDIT = 'inventory.edit'; // uvoz, potvrda mapiranja, lokacije

    public const COURIER_VIEW = 'courier.view'; // pošiljke, obračuni kurira

    public const COURIER_EDIT = 'courier.edit'; // uvoz obračuna, ručno vezivanje
    public const MARKETING_VIEW = 'marketing.view';

    // Knjigovodstvo i kontrole
    public const ERP_RECONCILE = 'erp.reconcile';
    public const PERIOD_LOCK = 'period.lock';
    public const CONTROLS_VIEW = 'controls.view';
    public const TAX_VIEW = 'tax.view';

    public const TAX_CONFIRM = 'tax.confirm'; // knjigovođa potvrđuje procjenu poreza i pravila (stope, rokovi)

    // Uprava i tehnika
    public const USERS_MANAGE = 'users.manage';
    public const SETTINGS_MANAGE = 'settings.manage';
    public const INTEGRATIONS_MANAGE = 'integrations.manage';
    public const AUDIT_VIEW = 'audit.view';

    public const ROLE_DIREKTOR = 'direktor';
    public const ROLE_ADMINISTRACIJA = 'administracija';
    public const ROLE_KNJIGOVODJA = 'knjigovodja';
    public const ROLE_VELEPRODAJA = 'veleprodaja';
    public const ROLE_NABAVKA = 'nabavka';
    public const ROLE_MARKETING = 'marketing';
    public const ROLE_TEHNICKI_ADMIN = 'tehnicki_admin';

    /** @return list<string> */
    public static function all(): array
    {
        $ref = new \ReflectionClass(self::class);

        return array_values(array_filter($ref->getConstants(), fn ($v, $k) => ! str_starts_with($k, 'ROLE_'), ARRAY_FILTER_USE_BOTH));
    }

    /** @return array<string, list<string>> */
    public static function roles(): array
    {
        $all = self::all();

        return [
            self::ROLE_DIREKTOR => $all,
            self::ROLE_ADMINISTRACIJA => [
                self::DOCUMENTS_VIEW, self::DOCUMENTS_UPLOAD, self::INVOICES_VIEW, self::INVOICES_ENTER, self::INVOICES_VERIFY,
                self::PAYMENTS_PREPARE, self::BANK_VIEW, self::BANK_IMPORT, self::BANK_RECONCILE, self::PLAN_VIEW,
                self::RECEIVABLES_VIEW_ALL, self::PURCHASING_VIEW, self::CONTROLS_VIEW, self::INVENTORY_VIEW, self::INVENTORY_EDIT, self::COURIER_VIEW, self::COURIER_EDIT,
            ],
            self::ROLE_KNJIGOVODJA => [
                self::DOCUMENTS_VIEW, self::INVOICES_VIEW, self::BANK_VIEW, self::BANK_RECONCILE, self::CREDIT_VIEW,
                self::ERP_RECONCILE, self::PERIOD_LOCK, self::CONTROLS_VIEW, self::TAX_VIEW, self::TAX_CONFIRM, self::RECEIVABLES_VIEW_ALL,
                self::PAYROLL_VIEW, self::EXPORT_SENSITIVE, self::AUDIT_VIEW, self::COURIER_VIEW,
            ],
            self::ROLE_VELEPRODAJA => [
                self::RECEIVABLES_VIEW_ASSIGNED, self::RECEIVABLES_PROMISES, self::COURIER_VIEW,
            ],
            self::ROLE_NABAVKA => [
                self::PURCHASING_VIEW, self::PURCHASING_EDIT, self::INVENTORY_VIEW, self::INVENTORY_EDIT, self::DOCUMENTS_VIEW,
            ],
            self::ROLE_MARKETING => [
                self::MARKETING_VIEW, self::INVENTORY_VIEW,
            ],
            self::ROLE_TEHNICKI_ADMIN => [
                self::INTEGRATIONS_MANAGE, self::CONTROLS_VIEW,
            ],
        ];
    }
}
