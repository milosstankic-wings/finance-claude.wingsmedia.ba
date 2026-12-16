<?php

namespace App\Domain\Reconciliation;

use App\Models\Invoice;

/** Jedan prijedlog uparivanja transakcije i fakture. Nikad ne mijenja stanje; to radi PaymentMatcher ili korisnik. */
final class MatchCandidate
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public readonly Invoice $invoice,
        public readonly string $amount,
        public readonly int $score,
        public readonly array $reasons,
        public readonly bool $referenceMatched,
        public readonly bool $partnerMatched,
        public readonly bool $amountMatched,
        public readonly bool $partial,
    ) {}

    /** Automatski smije samo: referenca + partner + valuta + iznos u toleranciji, ne djelimično. */
    public function isAutoEligible(): bool
    {
        return $this->referenceMatched && $this->partnerMatched && $this->amountMatched && ! $this->partial;
    }
}
