<?php

namespace App\Domain\Invoices;

final class InvoiceType
{
    public const INVOICE = 'invoice';         // obična faktura
    public const PROFORMA = 'proforma';       // predračun
    public const ADVANCE = 'advance';         // avansna faktura
    public const FINAL = 'final';             // konačna faktura
    public const CREDIT_NOTE = 'credit_note'; // knjižno odobrenje

    public const DIRECTION_PAYABLE = 'payable';       // ulazna
    public const DIRECTION_RECEIVABLE = 'receivable'; // izlazna

    /** Tipovi koji sami po sebi predstavljaju obavezu (ne izvor avansa). */
    public const OBLIGATION_TYPES = [self::INVOICE, self::FINAL];

    /** Tipovi iz kojih se avans primjenjuje na konačnu fakturu. */
    public const ADVANCE_SOURCE_TYPES = [self::PROFORMA, self::ADVANCE];
}
