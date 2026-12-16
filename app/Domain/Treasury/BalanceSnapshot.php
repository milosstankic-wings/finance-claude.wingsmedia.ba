<?php

namespace App\Domain\Treasury;

/**
 * Stanje jednog računa na dan. Svi iznosi su decimalni stringovi u valuti računa; null = nedostupno.
 */
final class BalanceSnapshot
{
    public const CONFIDENCE_OK = 'ok';

    public const CONFIDENCE_STALE = 'stale';

    public const CONFIDENCE_MISSING = 'missing';

    public function __construct(
        public readonly int $bankAccountId,
        public readonly string $currency,
        public readonly string $asOf,
        /** Knjižni saldo računa (može biti negativan do limita). null kad nema početnog stanja. */
        public readonly ?string $bookBalance,
        /** Vlastita sredstva: max(0, knjižni saldo). */
        public readonly ?string $ownFunds,
        /** Iskorišćeno prekoračenje; računa se jednom (iz negativnog salda ili iz posebno iskazanog povlačenja). */
        public readonly string $overdraftUsed,
        public readonly string $overdraftLimit,
        public readonly string $overdraftFree,
        /** Nepodmirene rezervacije kartica; oduzimaju se od raspoloživog, ne od salda. */
        public readonly string $reservations,
        /** Neto pozicija za projekciju: saldo − posebno iskazano povlačenje − rezervacije. */
        public readonly ?string $netPosition,
        public readonly ?string $lastStatementDate,
        public readonly string $confidence,
        public readonly ?string $confidenceNote = null,
    ) {}

    public function isReliable(): bool
    {
        return $this->confidence === self::CONFIDENCE_OK && $this->bookBalance !== null;
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
