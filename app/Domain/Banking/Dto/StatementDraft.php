<?php

namespace App\Domain\Banking\Dto;

/**
 * Normalizovani nacrt izvoda nezavisan od banke i formata. Nepoznato polje je null, nikad nula.
 */
final class StatementDraft
{
    /**
     * @param  list<StatementLineDraft>  $lines
     * @param  list<string>  $warnings  upozorenja parsera (šta nije pročitano ili je pretpostavljeno)
     */
    public function __construct(
        public ?string $bankCode = null,
        public ?string $accountNumber = null,
        public ?string $iban = null,
        public ?string $currency = null,
        public ?string $statementNumber = null,
        public ?string $statementDate = null,
        public ?string $openingBalance = null,
        public ?string $closingBalance = null,
        public ?string $totalDebit = null,
        public ?string $totalCredit = null,
        public array $lines = [],
        public array $warnings = [],
        public ?string $parser = null,
        public ?string $periodFrom = null,
        public ?string $periodTo = null,
        public array $meta = [],
    ) {}

    public function fiscalYear(): ?int
    {
        $date = $this->statementDate ?? $this->periodTo ?? $this->periodFrom;

        return $date ? (int) substr($date, 0, 4) : null;
    }

    public function normalizedIban(): ?string
    {
        return $this->iban === null ? null : strtoupper(str_replace(' ', '', $this->iban));
    }

    /** Hash normalizovanog sadržaja: isti broj izvoda s drugim sadržajem traži provjeru. */
    public function contentHash(): string
    {
        $payload = [
            'account' => $this->accountNumber,
            'currency' => $this->currency,
            'number' => $this->statementNumber,
            'date' => $this->statementDate,
            'opening' => $this->openingBalance,
            'closing' => $this->closingBalance,
            'lines' => array_map(fn (StatementLineDraft $l) => [
                $l->bookingDate, $l->valueDate, $l->bankReference, $l->description, $l->debit, $l->credit, $l->counterpartyAccount,
            ], $this->lines),
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE));
    }
}
