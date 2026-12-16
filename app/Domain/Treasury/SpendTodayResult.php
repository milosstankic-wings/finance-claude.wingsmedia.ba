<?php

namespace App\Domain\Treasury;

/**
 * Odgovor na „koliko mogu potrošiti danas bez novog duga“. Iznosi u KM kao decimalni stringovi.
 * Kad je confidence = cannot_confirm, max_amount_bam je null; provisional_amount_bam je samo informativan.
 */
final class SpendTodayResult
{
    public const OK = 'ok';

    public const CANNOT_CONFIRM = 'cannot_confirm';

    public function __construct(
        public readonly string $today,
        public readonly string $scenarioCode,
        public readonly string $confidence,
        public readonly ?string $maxAmountBam,
        public readonly ?string $provisionalAmountBam,
        public readonly ?int $payoutAccountId,
        public readonly string $reserveBam,
        public readonly ?string $lowestBalance,
        public readonly ?string $lowestDate,
        public readonly ?string $shortfallAmount,
        public readonly ?string $shortfallFirstDate,
        public readonly ?string $negativeFirstDate,
        /** @var list<string> */
        public readonly array $missingInputs,
        /** @var list<string> */
        public readonly array $explanation,
        /** @var list<string> */
        public readonly array $warnings,
        public readonly ?Forecast $forecast = null,
        public readonly ?Forecast $verification = null,
    ) {}

    public function toArray(): array
    {
        return [
            'today' => $this->today,
            'scenario' => $this->scenarioCode,
            'confidence' => $this->confidence,
            'max_amount_bam' => $this->maxAmountBam,
            'provisional_amount_bam' => $this->provisionalAmountBam,
            'payout_account_id' => $this->payoutAccountId,
            'reserve_bam' => $this->reserveBam,
            'lowest_balance' => $this->lowestBalance,
            'lowest_date' => $this->lowestDate,
            'shortfall_amount' => $this->shortfallAmount,
            'shortfall_first_date' => $this->shortfallFirstDate,
            'negative_first_date' => $this->negativeFirstDate,
            'missing_inputs' => $this->missingInputs,
            'explanation' => $this->explanation,
            'warnings' => $this->warnings,
        ];
    }
}
