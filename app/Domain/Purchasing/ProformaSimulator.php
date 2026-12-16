<?php

namespace App\Domain\Purchasing;

use App\Domain\Money\Money;
use App\Domain\Settings\Settings;
use App\Domain\Treasury\ForecastEngine;
use App\Domain\Treasury\FxConverter;
use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\Scenario;
use Illuminate\Support\Carbon;

/**
 * Simulator proforme (codex 5). Razdvaja nabavni trošak (roba + prevoz + carina + špedicija) od novca potrebnog za uvoz
 * (isto + uvozni PDV, koji se vraća i zato je potreba za novcem, ne trošak). Daje četiri varijante: redovna, smanjena,
 * odgođena, bez kupovine; za svaku najniži saldo i datum kroz projekciju, potreban kredit, količinu koja staje u budžet
 * uz MOQ i pakovanje, upozorenje na isporuku poslije sezone.
 */
class ProformaSimulator
{
    public const VARIANTS = ['regular' => 'Redovna narudžba', 'reduced' => 'Smanjena (pola)', 'deferred' => 'Odgođena (+30 dana)', 'none' => 'Bez kupovine'];

    public function __construct(
        private readonly ForecastEngine $engine,
        private readonly FxConverter $fx,
        private readonly Settings $settings,
    ) {}

    /** @return array{variants: array<string, array<string, mixed>>, rate: ?string, rate_source: string, warnings: list<string>, reserve: string, account: ?array} */
    public function simulate(Organization $organization, Scenario $scenario, ProformaInput $input, Carbon $today): array
    {
        [$rate, $rateSource] = $this->rate($input, $today);
        $warnings = [];
        if ($rate === null) {
            $warnings[] = sprintf('Nema kursa za %s: iznosi u KM nisu dostupni, unesi kurs ručno.', $input->currency);
        }
        $account = $this->payoutAccount($organization, $input->payoutAccountId);
        if ($account === null) {
            $warnings[] = 'Nema aktivnog KM računa za simulaciju plaćanja.';
        }
        $reserve = (string) $this->settings->get(Settings::RESERVE_BAM, $organization->id);
        $horizon = max((int) $this->settings->get(Settings::HORIZON_DAYS, $organization->id), 91);

        $variants = [];
        $reducedQty = $this->fitToPack((int) floor($input->quantity / 2), $input);
        foreach ([
            'regular' => $input,
            'reduced' => $input->with(['quantity' => $reducedQty]),
            'deferred' => $input->with(['order_date' => $input->orderDate->copy()->addDays(30)->toDateString()]),
            'none' => $input->with(['quantity' => 0]),
        ] as $code => $variant) {
            $calc = $this->calculate($variant, $rate);
            $events = [];
            if ($account !== null && $rate !== null) {
                foreach ($calc['schedule'] as $s) {
                    if ($s['amount_bam'] !== null && ! Money::isZero($s['amount_bam'])) {
                        $events[] = ['bank_account_id' => $account->id, 'amount' => $s['amount_bam'], 'date' => $s['date'], 'title' => $s['label'], 'certainty' => $s['certainty']];
                    }
                }
            }
            $projection = $this->project($organization, $scenario, $today, $horizon, $events, $reserve);
            $calc['projection'] = $projection;
            $calc['needed_credit'] = $projection['lowest'] === null ? null : Money::round(Money::max('0', Money::sub($reserve, $projection['lowest'])));
            $days = max(30, $input->productionDays + $input->transitDays + $input->vatRefundDays);
            $calc['interest_cost_bam'] = $calc['needed_credit'] === null || Money::isZero($calc['needed_credit']) ? '0.00'
                : Money::round(Money::mul(Money::mul($calc['needed_credit'], Money::div($input->interestPctYear, '100')), Money::div((string) $days, '365')));
            $calc['fits_budget_quantity'] = $this->quantityWithinBudget($variant, $rate);
            $calc['season_warning'] = $input->seasonEnd !== null && $variant->quantity > 0 && Carbon::parse($calc['receipt_date'])->gt($input->seasonEnd)
                ? sprintf('Prijem %s je poslije kraja sezone %s.', Carbon::parse($calc['receipt_date'])->format('d.m.Y'), $input->seasonEnd->format('d.m.Y')) : null;
            $calc['moq_warning'] = $variant->quantity > 0 && $input->moq > 0 && $variant->quantity < $input->moq ? sprintf('Količina %d je ispod MOQ %d.', $variant->quantity, $input->moq) : null;
            $calc['label'] = self::VARIANTS[$code];
            $variants[$code] = $calc;
        }

        return ['variants' => $variants, 'rate' => $rate, 'rate_source' => $rateSource, 'warnings' => $warnings, 'reserve' => $reserve, 'account' => $account?->only(['id', 'name'])];
    }

    /** Čisti obračun jedne varijante, bez projekcije. Bez kursa iznosi u KM ostaju null. */
    public function calculate(ProformaInput $v, ?string $rate): array
    {
        $qty = (string) $v->quantity;
        $gross = Money::mul($qty, $v->unitPrice);
        $discount = Money::mul($gross, Money::div($v->discountPct, '100'));
        $goods = Money::sub($gross, $discount);                 // u valuti dobavljača
        $advance = Money::mul($goods, Money::div($v->advancePct, '100'));
        $balance = Money::sub($goods, $advance);
        $toBam = fn (string $a) => $rate === null ? null : Money::round(Money::mul($a, $rate), 4);
        $goodsBam = $toBam($goods);
        $freight = $v->quantity > 0 ? $v->freightBam : '0';
        $forwarding = $v->quantity > 0 ? $v->forwardingBam : '0';
        $duty = $goodsBam === null ? null : Money::mul(Money::add($goodsBam, $freight), Money::div($v->customsDutyPct, '100'));
        $vatBase = $goodsBam === null ? null : Money::add($goodsBam, $freight, $duty, $forwarding);
        $importVat = $vatBase === null ? null : Money::mul($vatBase, Money::div($v->importVatPct, '100'));
        $landed = $vatBase;                                                                   // nabavni trošak u KM (bez PDV-a)
        $cashForImport = $vatBase === null ? null : Money::add($vatBase, $importVat);          // novac potreban za uvoz
        $fxRisk = $goodsBam === null ? null : Money::mul($goodsBam, Money::div($v->fxRiskPct, '100'));
        $expectedReturns = $goodsBam === null ? null : Money::mul($goodsBam, Money::div($v->expectedReturnsPct, '100'));

        $advanceDate = $v->orderDate->copy();
        $balanceDate = $v->orderDate->copy()->addDays($v->productionDays);
        $receiptDate = $balanceDate->copy()->addDays($v->transitDays);
        $refundDate = $receiptDate->copy()->addDays($v->vatRefundDays);
        $schedule = [];
        if ($v->quantity > 0) {
            $importCosts = $vatBase === null ? null : Money::add($freight, $duty, $forwarding, $importVat);
            $schedule[] = ['date' => $advanceDate->toDateString(), 'label' => 'Avans dobavljaču', 'amount' => Money::neg($advance), 'currency' => $v->currency, 'amount_bam' => $goodsBam === null ? null : Money::neg($toBam($advance)), 'certainty' => 'confirmed'];
            $schedule[] = ['date' => $balanceDate->toDateString(), 'label' => 'Ostatak prije otpreme', 'amount' => Money::neg($balance), 'currency' => $v->currency, 'amount_bam' => $goodsBam === null ? null : Money::neg($toBam($balance)), 'certainty' => 'confirmed'];
            $schedule[] = ['date' => $receiptDate->toDateString(), 'label' => 'Uvoz: prevoz, carina, špedicija, uvozni PDV', 'amount' => $importCosts === null ? null : Money::neg($importCosts), 'currency' => 'BAM', 'amount_bam' => $importCosts === null ? null : Money::neg($importCosts), 'certainty' => 'confirmed'];
            $schedule[] = ['date' => $refundDate->toDateString(), 'label' => 'Povrat / odbitak uvoznog PDV-a', 'amount' => $importVat, 'currency' => 'BAM', 'amount_bam' => $importVat, 'certainty' => 'estimated'];
        }
        $r = fn (?string $a) => $a === null ? null : Money::round($a);

        return [
            'quantity' => $v->quantity, 'currency' => $v->currency, 'order_date' => $v->orderDate->toDateString(),
            'goods' => $r($goods), 'discount' => $r($discount), 'advance' => $r($advance), 'balance' => $r($balance),
            'goods_bam' => $r($goodsBam), 'freight_bam' => $r($freight), 'duty_bam' => $r($duty), 'forwarding_bam' => $r($forwarding), 'import_vat_bam' => $r($importVat),
            'landed_cost_bam' => $r($landed), 'cash_for_import_bam' => $r($cashForImport), 'unit_landed_bam' => $landed === null || $v->quantity === 0 ? null : Money::round(Money::div($landed, $qty)),
            'fx_risk_bam' => $r($fxRisk), 'expected_returns_bam' => $r($expectedReturns),
            'advance_date' => $advanceDate->toDateString(), 'balance_date' => $balanceDate->toDateString(), 'receipt_date' => $receiptDate->toDateString(), 'vat_refund_date' => $refundDate->toDateString(),
            'schedule' => array_map(fn ($s) => array_merge($s, ['amount' => $r($s['amount']), 'amount_bam' => $r($s['amount_bam'])]), $schedule),
        ];
    }

    /** Najveća količina (po pakovanju, ≥ MOQ) čiji novac za uvoz staje u budžet; 0 kad ni MOQ ne staje; null bez budžeta ili kursa. */
    public function quantityWithinBudget(ProformaInput $v, ?string $rate): ?int
    {
        if ($v->budgetBam === null || $rate === null || Money::isZero($v->unitPrice)) {
            return null;
        }
        $dutyFactor = Money::add('1', Money::div($v->customsDutyPct, '100'));
        $vatFactor = Money::add('1', Money::div($v->importVatPct, '100'));
        $unitBam = Money::mul(Money::mul($v->unitPrice, Money::sub('1', Money::div($v->discountPct, '100'))), $rate);
        $unitCash = Money::mul(Money::mul($unitBam, $dutyFactor), $vatFactor);
        $fixed = Money::mul(Money::add(Money::mul($v->freightBam, $dutyFactor), $v->forwardingBam), $vatFactor);
        $left = Money::sub($v->budgetBam, $fixed);
        if (Money::cmp($left, '0') <= 0 || Money::isZero($unitCash)) {
            return 0;
        }
        $qty = $this->fitToPack((int) floor((float) Money::div($left, $unitCash, 8)), $v);

        return $qty < $v->moq ? 0 : $qty;
    }

    private function fitToPack(int $qty, ProformaInput $v): int
    {
        return max(0, (int) (floor($qty / $v->packSize) * $v->packSize));
    }

    private function project(Organization $organization, Scenario $scenario, Carbon $today, int $horizon, array $events, string $reserve): array
    {
        $forecast = $this->engine->project($organization, $scenario, $today, $horizon, ['extra_events' => $events]);
        $lowest = null;
        $lowestDate = null;
        $belowReserve = null;
        $missing = 0;
        foreach ($forecast->days as $day) {
            if ($day['consolidated'] === null) {
                $missing++;

                continue;
            }
            $available = $day['consolidated']['available'];
            if ($lowest === null || Money::cmp($available, $lowest) < 0) {
                $lowest = $available;
                $lowestDate = $day['date'];
            }
            if ($belowReserve === null && Money::cmp($available, $reserve) < 0) {
                $belowReserve = $day['date'];
            }
        }

        return ['lowest' => $lowest === null ? null : Money::round($lowest), 'lowest_date' => $lowestDate, 'below_reserve_from' => $belowReserve, 'missing_days' => $missing, 'horizon_days' => $horizon, 'warnings' => array_slice($forecast->warnings, 0, 5)];
    }

    /** @return array{0: ?string, 1: string} */
    private function rate(ProformaInput $input, Carbon $today): array
    {
        if ($input->fxRate !== null) {
            return [$input->fxRate, 'ručno'];
        }
        if ($input->currency === 'BAM') {
            return ['1', 'KM'];
        }
        $rate = $this->fx->rateToBam($input->currency, $today);

        return [$rate, $rate === null ? 'nema' : 'kursna lista'];
    }

    private function payoutAccount(Organization $organization, ?int $id): ?BankAccount
    {
        $q = BankAccount::where('organization_id', $organization->id)->where('is_active', true);

        return $id ? $q->where('id', $id)->first() : $q->where('currency', config('treasury.consolidation_currency', 'BAM'))->orderByRaw("case type when 'current' then 0 else 1 end")->first();
    }
}
