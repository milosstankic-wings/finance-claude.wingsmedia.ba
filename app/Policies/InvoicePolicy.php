<?php

namespace App\Policies;

use App\Domain\Access\Permissions;
use App\Domain\Access\Scope;
use App\Models\Invoice;
use App\Models\User;

class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permissions::INVOICES_VIEW) || $user->can(Permissions::RECEIVABLES_VIEW_ALL) || $user->can(Permissions::RECEIVABLES_VIEW_ASSIGNED);
    }

    /** Veleprodaja vidi samo izlazne fakture svojih kupaca; direktan link ne zaobilazi opseg. */
    public function view(User $user, Invoice $invoice): bool
    {
        if ($user->can(Permissions::INVOICES_VIEW)) {
            return true;
        }
        if ($invoice->direction === 'receivable' && $user->can(Permissions::RECEIVABLES_VIEW_ALL)) {
            return true;
        }

        return $invoice->direction === 'receivable' && Scope::forUser($user)->canSeePartner($invoice->partner_id);
    }

    public function create(User $user): bool
    {
        return $user->can(Permissions::INVOICES_ENTER);
    }

    public function verify(User $user, Invoice $invoice): bool
    {
        return $user->can(Permissions::INVOICES_VERIFY);
    }

    /** Odobrenje: pravo + ne vlastiti unos ni vlastita provjera. */
    public function approve(User $user, Invoice $invoice): bool
    {
        return $user->can(Permissions::INVOICES_APPROVE)
            && $user->id !== $invoice->entered_by
            && $user->id !== $invoice->verified_by;
    }

    public function reject(User $user, Invoice $invoice): bool
    {
        return $user->can(Permissions::INVOICES_VERIFY) || $user->can(Permissions::INVOICES_APPROVE);
    }

    public function cancel(User $user, Invoice $invoice): bool
    {
        return $user->can(Permissions::INVOICES_APPROVE);
    }

    public function allocate(User $user, Invoice $invoice): bool
    {
        return $user->can(Permissions::BANK_RECONCILE);
    }

    public function planPayment(User $user, Invoice $invoice): bool
    {
        return $user->can(Permissions::PAYMENTS_PREPARE);
    }

    public function reconcile(User $user, Invoice $invoice): bool
    {
        return $user->can(Permissions::ERP_RECONCILE);
    }
}
