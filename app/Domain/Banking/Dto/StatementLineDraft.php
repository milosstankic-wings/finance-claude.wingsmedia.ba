<?php

namespace App\Domain\Banking\Dto;

/**
 * Jedna stavka izvoda kako ju je parser pročitao. Iznosi su decimalni stringovi; nepoznato je null.
 */
final class StatementLineDraft
{
    /** @param array<string, mixed> $raw neobrađene vrijednosti iz izvora (npr. KM protivvrijednost, originalne kolone) */
    public function __construct(
        public ?string $bookingDate = null,
        public ?string $valueDate = null,
        public ?string $bankReference = null,
        public ?string $counterpartyName = null,
        public ?string $counterpartyAccount = null,
        public ?string $counterpartyBank = null,
        public ?string $description = null,
        public ?string $paymentReference = null,
        public ?string $debit = null,
        public ?string $credit = null,
        public ?string $runningBalance = null,
        public array $raw = [],
    ) {}

    public function toArray(): array
    {
        return [
            'booking_date' => $this->bookingDate,
            'value_date' => $this->valueDate,
            'bank_reference' => $this->bankReference,
            'counterparty_name' => $this->counterpartyName,
            'counterparty_account' => $this->counterpartyAccount,
            'counterparty_bank' => $this->counterpartyBank,
            'description' => $this->description,
            'payment_reference' => $this->paymentReference,
            'debit' => $this->debit,
            'credit' => $this->credit,
            'running_balance' => $this->runningBalance,
            'raw' => $this->raw,
        ];
    }
}
