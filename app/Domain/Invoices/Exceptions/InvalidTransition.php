<?php

namespace App\Domain\Invoices\Exceptions;

use App\Domain\Invoices\InvoiceStatus;

class InvalidTransition extends InvoiceRuleViolation
{
    public static function between(string $from, string $to): self
    {
        return new self(sprintf('Prelaz iz „%s“ u „%s“ nije dozvoljen.', InvoiceStatus::label($from), InvoiceStatus::label($to)));
    }
}
