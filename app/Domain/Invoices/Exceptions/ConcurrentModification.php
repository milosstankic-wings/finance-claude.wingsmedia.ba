<?php

namespace App\Domain\Invoices\Exceptions;

/** Neko drugi je u međuvremenu promijenio fakturu: osvježi prikaz i pokušaj ponovo. */
class ConcurrentModification extends InvoiceRuleViolation
{
    public static function forInvoice(int $id): self
    {
        return new self("Faktura #{$id} je u međuvremenu promijenjena od strane druge osobe. Osvježi prikaz i provjeri stanje.");
    }
}
