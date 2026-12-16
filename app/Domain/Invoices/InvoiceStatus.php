<?php

namespace App\Domain\Invoices;

/**
 * Kanonski statusi obaveze (codex 9.6) i dozvoljeni prelazi.
 */
final class InvoiceStatus
{
    public const RECEIVED = 'received';                 // Zaprimljeno
    public const RECOGNIZED = 'recognized';             // Prepoznato
    public const VERIFIED = 'verified';                 // Provjereno
    public const AWAITING_APPROVAL = 'awaiting_approval'; // Čeka odobrenje
    public const APPROVED = 'approved';                 // Odobreno
    public const PAYMENT_PLANNED = 'payment_planned';   // Planirano plaćanje
    public const PARTIALLY_PAID = 'partially_paid';     // Djelimično plaćeno
    public const PAID = 'paid';                         // Plaćeno
    public const RECONCILED = 'reconciled';             // Usklađeno sa knjigovodstvom
    public const REJECTED = 'rejected';                 // Odbijeno
    public const DUPLICATE = 'duplicate';               // Duplikat
    public const CANCELLED = 'cancelled';               // Stornirano

    public const LABELS = [
        self::RECEIVED => 'Zaprimljeno',
        self::RECOGNIZED => 'Prepoznato',
        self::VERIFIED => 'Provjereno',
        self::AWAITING_APPROVAL => 'Čeka odobrenje',
        self::APPROVED => 'Odobreno',
        self::PAYMENT_PLANNED => 'Planirano plaćanje',
        self::PARTIALLY_PAID => 'Djelimično plaćeno',
        self::PAID => 'Plaćeno',
        self::RECONCILED => 'Usklađeno sa knjigovodstvom',
        self::REJECTED => 'Odbijeno',
        self::DUPLICATE => 'Duplikat',
        self::CANCELLED => 'Stornirano',
    ];

    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        self::RECEIVED => [self::RECOGNIZED, self::VERIFIED, self::REJECTED, self::DUPLICATE, self::CANCELLED],
        self::RECOGNIZED => [self::VERIFIED, self::REJECTED, self::DUPLICATE, self::CANCELLED],
        self::VERIFIED => [self::AWAITING_APPROVAL, self::APPROVED, self::REJECTED, self::CANCELLED],
        self::AWAITING_APPROVAL => [self::APPROVED, self::REJECTED, self::CANCELLED],
        self::APPROVED => [self::PAYMENT_PLANNED, self::PARTIALLY_PAID, self::PAID, self::CANCELLED],
        self::PAYMENT_PLANNED => [self::APPROVED, self::PARTIALLY_PAID, self::PAID, self::CANCELLED],
        self::PARTIALLY_PAID => [self::PARTIALLY_PAID, self::PAID, self::APPROVED, self::CANCELLED],
        self::PAID => [self::RECONCILED, self::PARTIALLY_PAID, self::APPROVED, self::CANCELLED],
        self::RECONCILED => [self::CANCELLED],
        self::REJECTED => [],
        self::DUPLICATE => [],
        self::CANCELLED => [],
    ];

    /** Statusi u kojima je obaveza priznata i ulazi u plan plaćanja. */
    public const OPEN_FOR_PAYMENT = [self::APPROVED, self::PAYMENT_PLANNED, self::PARTIALLY_PAID];

    /** Statusi koji se ne računaju kao obaveza. */
    public const CLOSED = [self::REJECTED, self::DUPLICATE, self::CANCELLED];

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function label(string $status): string
    {
        return self::LABELS[$status] ?? $status;
    }
}
