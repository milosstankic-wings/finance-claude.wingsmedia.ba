<?php

namespace App\Domain\Purchasing;

use App\Domain\Money\Money;
use Illuminate\Support\Carbon;

/** Ulaz simulatora proforme. Iznosi kao decimalni stringovi; postoci kao npr. "17" za 17 %. */
final class ProformaInput
{
    public function __construct(
        public readonly string $currency,            // valuta dobavljača
        public readonly int $quantity,
        public readonly string $unitPrice,
        public readonly string $discountPct,
        public readonly ?string $fxRate,             // kurs prema KM; null = iz kursne liste ili fiksni (EUR)
        public readonly string $advancePct,          // % avansa pri narudžbi
        public readonly Carbon $orderDate,
        public readonly int $productionDays,         // ostatak se plaća prije otpreme (kraj proizvodnje)
        public readonly int $transitDays,            // prevoz do prijema (uvozni troškovi na dan prijema)
        public readonly string $freightBam,          // prevoz (KM)
        public readonly string $customsDutyPct,      // carina na (roba + prevoz)
        public readonly string $forwardingBam,       // špedicija (KM)
        public readonly string $importVatPct,        // uvozni PDV na (roba + prevoz + carina + špedicija)
        public readonly int $vatRefundDays,          // za koliko dana se povrat / odbitak PDV-a vraća kao novac
        public readonly string $fxRiskPct,           // koliko % slabljenja KM prema valuti dobavljača se testira
        public readonly string $interestPctYear,     // kamata na eventualni kredit (godišnja)
        public readonly string $expectedReturnsPct,  // očekivani povrati (informativno, ne smanjuje nabavku)
        public readonly int $moq,
        public readonly int $packSize,
        public readonly ?Carbon $seasonEnd,
        public readonly ?string $budgetBam,          // novac predviđen za uvoz; null = bez ograničenja
        public readonly ?int $payoutAccountId = null,
    ) {}

    public static function fromArray(array $a): self
    {
        $num = fn ($k, $d = '0') => isset($a[$k]) && $a[$k] !== '' ? (self::parseNumber((string) $a[$k]) ?? $d) : $d;

        return new self(
            currency: strtoupper($a['currency'] ?? 'EUR'),
            quantity: max(0, (int) ($a['quantity'] ?? 0)),
            unitPrice: $num('unit_price'),
            discountPct: $num('discount_pct'),
            fxRate: isset($a['fx_rate']) && $a['fx_rate'] !== '' ? self::parseRate((string) $a['fx_rate']) : null,
            advancePct: $num('advance_pct', '30'),
            orderDate: isset($a['order_date']) && $a['order_date'] !== '' ? Carbon::parse($a['order_date']) : Carbon::today(),
            productionDays: max(0, (int) ($a['production_days'] ?? 45)),
            transitDays: max(0, (int) ($a['transit_days'] ?? 14)),
            freightBam: $num('freight_bam'),
            customsDutyPct: $num('customs_duty_pct'),
            forwardingBam: $num('forwarding_bam'),
            importVatPct: $num('import_vat_pct', '17'),
            vatRefundDays: max(0, (int) ($a['vat_refund_days'] ?? 60)),
            fxRiskPct: $num('fx_risk_pct', '0'),
            interestPctYear: $num('interest_pct_year', '0'),
            expectedReturnsPct: $num('expected_returns_pct', '0'),
            moq: max(0, (int) ($a['moq'] ?? 0)),
            packSize: max(1, (int) ($a['pack_size'] ?? 1)),
            seasonEnd: isset($a['season_end']) && $a['season_end'] !== '' ? Carbon::parse($a['season_end']) : null,
            budgetBam: isset($a['budget_bam']) && $a['budget_bam'] !== '' ? self::parseNumber((string) $a['budget_bam']) : null,
            payoutAccountId: isset($a['payout_account_id']) && $a['payout_account_id'] !== '' ? (int) $a['payout_account_id'] : null,
        );
    }

    /** Mašinski zapis (tačno 4 decimale, iz toArray) se uzima doslovno; sve ostalo kao korisnički unos (1.234,56 ili 1234.56). */
    public static function parseNumber(string $text): ?string
    {
        $t = trim($text);
        if (preg_match('/^-?\d+\.\d{4}$/', $t)) {
            return bcadd($t, '0', 4);
        }

        return Money::parse($t);
    }

    /** Kurs nikad nema separator hiljada: tačka ili zarez je decimalni. */
    public static function parseRate(string $text): ?string
    {
        $t = str_replace(',', '.', trim($text));

        return is_numeric($t) ? bcadd($t, '0', 8) : null;
    }

    public function with(array $changes): self
    {
        return self::fromArray(array_merge($this->toArray(), $changes));
    }

    public function toArray(): array
    {
        return [
            'currency' => $this->currency, 'quantity' => $this->quantity, 'unit_price' => $this->unitPrice, 'discount_pct' => $this->discountPct, 'fx_rate' => $this->fxRate,
            'advance_pct' => $this->advancePct, 'order_date' => $this->orderDate->toDateString(), 'production_days' => $this->productionDays, 'transit_days' => $this->transitDays,
            'freight_bam' => $this->freightBam, 'customs_duty_pct' => $this->customsDutyPct, 'forwarding_bam' => $this->forwardingBam, 'import_vat_pct' => $this->importVatPct,
            'vat_refund_days' => $this->vatRefundDays, 'fx_risk_pct' => $this->fxRiskPct, 'interest_pct_year' => $this->interestPctYear, 'expected_returns_pct' => $this->expectedReturnsPct,
            'moq' => $this->moq, 'pack_size' => $this->packSize, 'season_end' => $this->seasonEnd?->toDateString(), 'budget_bam' => $this->budgetBam, 'payout_account_id' => $this->payoutAccountId,
        ];
    }
}
