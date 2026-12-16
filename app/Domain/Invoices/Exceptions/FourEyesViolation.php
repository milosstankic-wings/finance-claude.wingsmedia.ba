<?php

namespace App\Domain\Invoices\Exceptions;

/** Osoba koja je unijela ili provjerila fakturu ne može je odobriti (codex 3, test 8). */
class FourEyesViolation extends InvoiceRuleViolation
{
}
