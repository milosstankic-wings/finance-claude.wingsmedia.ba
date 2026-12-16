<?php

namespace App\Domain\Invoices\Exceptions;

/** Kršenje poslovnog pravila faktura (poruka na srpskom, za prikaz korisniku). */
class InvoiceRuleViolation extends \DomainException
{
}
