<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use App\Domain\Settings\Settings;
use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\PlanEvent;
use App\Models\Scenario;
use Illuminate\Support\Carbon;

/**
 * Gornja granica jednokratne isplate danas (codex 4.3):
 * max(0, min po danima konzervativnog horizonta uključujući danas (projektovano raspoloživo − obavezna rezerva)),
 * ograničeno vlastitim novcem računa s kojeg se plaća, zatim ponovna simulacija s tom isplatom.
 * Nedostatak bitnog ulaza daje „Nije moguće potvrditi“, nikad zeleno odobrenje.
 */
class SpendToday
{
    public function __construct(
        private readonly ForecastEngine $engine,
        private readonly Settings $settings,
    ) {}

    public function calculate(Organization $organization, Scenario $scenario, Carbon $today, ?int $payoutAccountId = null): SpendTodayResult
    {
        $today = $today->copy()->startOfDay();
        $horizon = (int) $this->settings->get(Settings::HORIZON_DAYS, $organization->id);
        $reserve = (string) $this->settings->get(Settings::RESERVE_BAM, $organization->id);
        $consolidation = config('treasury.consolidation_currency', 'BAM');

        $forecast = $this->engine->project($organization, $scenario, $today, $horizon);
        $missing = $this->missingInputs($organization, $forecast, $today);
        $explanation = [];
        $warnings = $forecast->warnings;
        if (! app(RecurringCosts::class)->hasPayroll($organization, $today)) {
            $warnings[] = 'U planu nema plata: unesi ih na ekranu Fiksni troškovi, inače je ovaj iznos previsok.';
        }

        $payoutAccount = $this->payoutAccount($organization, $payoutAccountId, $consolidation);
        if ($payoutAccount === null) {
            $missing[] = sprintf('Nema aktivnog %s računa s kojeg bi se platilo', $consolidation);
        }

        // 1. Margina po danima: konsolidovano raspoloživo − rezerva.
        $minMargin = null;
        $lowest = null;
        $lowestDate = null;
        $shortfallFirst = null;
        $shortfallMax = '0';
        $negativeFirst = null;
        $consolidatedMissingDays = 0;
        foreach ($forecast->days as $day) {
            if ($day['consolidated'] === null) {
                $consolidatedMissingDays++;

                continue;
            }
            $available = $day['consolidated']['available'];
            $margin = Money::sub($available, $reserve);
            if ($lowest === null || Money::cmp($available, $lowest) < 0) {
                $lowest = $available;
                $lowestDate = $day['date'];
            }
            if ($minMargin === null || Money::cmp($margin, $minMargin) < 0) {
                $minMargin = $margin;
            }
            if (Money::cmp($margin, '0') < 0) {
                $shortfallFirst ??= $day['date'];
                $shortfallMax = Money::max($shortfallMax, Money::neg($margin));
            }
            if (Money::cmp($available, '0') < 0) {
                $negativeFirst ??= $day['date'];
            }
        }
        if ($consolidatedMissingDays > 0) {
            $missing[] = sprintf('Konsolidovani pogled nedostupan za %d dana (nedostaje kurs ili početni saldo)', $consolidatedMissingDays);
        }

        $explanation[] = sprintf('Horizont: %d dana od %s, scenarij „%s“, rezerva %s.', $horizon, $today->format('d.m.Y'), $scenario->name, Money::format($reserve));
        if ($forecast->firstDay() && $forecast->firstDay()['consolidated'] !== null) {
            $explanation[] = sprintf('Raspoloživo danas (svi računi u KM, bez kreditnih limita): %s.', Money::format($forecast->firstDay()['consolidated']['available']));
        }
        if ($lowest !== null) {
            $explanation[] = sprintf('Najniže projektovano raspoloživo: %s dana %s.', Money::format($lowest), Carbon::parse($lowestDate)->format('d.m.Y'));
        }

        $amount = null;
        if ($minMargin !== null) {
            $amount = Money::max('0', $minMargin);
            $explanation[] = sprintf('Najmanja razlika (raspoloživo − rezerva) kroz horizont: %s → gornja granica %s.', Money::format($minMargin), Money::format($amount));
        }

        // 2. Ograničenje računom isplate: isplata ne smije napraviti novi dug na tom računu.
        if ($amount !== null && $payoutAccount !== null) {
            $accountFloor = null;
            foreach ($forecast->days as $day) {
                $row = $day['accounts'][$payoutAccount->id] ?? null;
                if ($row === null || $row['available'] === null) {
                    continue;
                }
                $accountFloor = $accountFloor === null ? $row['available'] : Money::min($accountFloor, $row['available']);
            }
            if ($accountFloor !== null) {
                $cap = Money::max('0', $accountFloor);
                if (Money::cmp($cap, $amount) < 0) {
                    $explanation[] = sprintf('Račun %s ima najmanje %s vlastitog novca kroz horizont: granica se spušta na %s.', $payoutAccount->name, Money::format($accountFloor), Money::format($cap));
                    $amount = $cap;
                }
            }
        }

        if ($amount !== null) {
            $amount = $this->floorToCents($amount);
        }

        // 3. Ponovna simulacija s konkretnom isplatom.
        $verification = null;
        if ($amount !== null && $payoutAccount !== null && Money::cmp($amount, '0') > 0) {
            $verification = $this->engine->project($organization, $scenario, $today, $horizon, [
                'extra_outflow' => ['bank_account_id' => $payoutAccount->id, 'amount' => $amount, 'date' => $today->toDateString()],
            ]);
            $problem = $this->verify($forecast, $verification, $payoutAccount->id, $reserve);
            if ($problem !== null) {
                $warnings[] = 'Ponovna simulacija nije potvrdila iznos: '.$problem;
                $explanation[] = 'Ponovna simulacija nije prošla, granica je 0 dok se ne provjeri ulaz.';
                $amount = '0.00';
            } else {
                $explanation[] = sprintf('Ponovna simulacija s isplatom %s danas: nijedan račun ne pada ispod dozvoljenog, dug ne raste, rezerva ostaje pokrivena.', Money::format($amount));
            }
        }

        if ($shortfallFirst !== null) {
            $explanation[] = sprintf('Manjak ispod rezerve: do %s, prvi put %s.', Money::format($shortfallMax), Carbon::parse($shortfallFirst)->format('d.m.Y'));
        }
        if ($negativeFirst !== null) {
            $explanation[] = sprintf('Projektovani minus (novi dug) prvi put %s.', Carbon::parse($negativeFirst)->format('d.m.Y'));
        }

        $confidence = $missing === [] ? SpendTodayResult::OK : SpendTodayResult::CANNOT_CONFIRM;
        if ($confidence === SpendTodayResult::CANNOT_CONFIRM) {
            $explanation[] = 'Nije moguće potvrditi: '.implode('; ', $missing).'.';
        }

        return new SpendTodayResult(
            today: $today->toDateString(),
            scenarioCode: $scenario->code,
            confidence: $confidence,
            maxAmountBam: $confidence === SpendTodayResult::OK ? $amount : null,
            provisionalAmountBam: $amount,
            payoutAccountId: $payoutAccount?->id,
            reserveBam: $reserve,
            lowestBalance: $lowest,
            lowestDate: $lowestDate,
            shortfallAmount: $shortfallFirst === null ? null : $shortfallMax,
            shortfallFirstDate: $shortfallFirst,
            negativeFirstDate: $negativeFirst,
            missingInputs: array_values(array_unique($missing)),
            explanation: $explanation,
            warnings: array_values(array_unique($warnings)),
            forecast: $forecast,
            verification: $verification,
        );
    }

    /** @return list<string> */
    private function missingInputs(Organization $organization, Forecast $forecast, Carbon $today): array
    {
        $missing = [];
        foreach ($forecast->accounts as $account) {
            $start = $account['start'];
            if ($start['bookBalance'] === null) {
                $missing[] = sprintf('Račun %s nema početno stanje', $account['name']);

                continue;
            }
            if ($start['confidence'] === BalanceSnapshot::CONFIDENCE_MISSING) {
                $missing[] = sprintf('Račun %s nema prihvaćen izvod', $account['name']);
            } elseif ($start['confidence'] === BalanceSnapshot::CONFIDENCE_STALE) {
                $missing[] = sprintf('Račun %s: %s', $account['name'], $start['confidenceNote']);
            }
        }

        $undated = PlanEvent::query()
            ->where('organization_id', $organization->id)
            ->where('is_probable', true)
            ->whereIn('status', ['planned', 'overdue'])
            ->whereNull('due_on')
            ->count();
        if ($undated > 0) {
            $missing[] = sprintf('%d neodobrenih vjerovatnih obaveza bez datuma dospijeća', $undated);
        }

        $unknownCosts = app(RecurringCosts::class)->unknownCount($organization, $today);
        if ($unknownCosts > 0) {
            $missing[] = sprintf('%d fiksnih troškova bez iznosa', $unknownCosts);
        }

        $fxMissing = [];
        foreach ($forecast->days as $day) {
            foreach ($day['missing_fx'] as $cur) {
                $fxMissing[$cur] = true;
            }
        }
        foreach (array_keys($fxMissing) as $cur) {
            $missing[] = sprintf('Nedostaje kurs za %s', $cur);
        }

        return $missing;
    }

    private function payoutAccount(Organization $organization, ?int $payoutAccountId, string $currency): ?BankAccount
    {
        $query = BankAccount::query()->where('organization_id', $organization->id)->where('is_active', true);
        if ($payoutAccountId !== null) {
            return (clone $query)->whereKey($payoutAccountId)->first();
        }

        return (clone $query)->where('currency', $currency)->where('type', 'current')->orderBy('id')->first()
            ?? (clone $query)->where('currency', $currency)->orderBy('id')->first();
    }

    /** Provjera ponovne simulacije: svaki račun, svaki dan, dozvoljeni pod, nema novog duga, rezerva pokrivena. */
    private function verify(Forecast $base, Forecast $with, int $payoutAccountId, string $reserve): ?string
    {
        foreach ($with->days as $i => $day) {
            $baseDay = $base->days[$i];
            foreach ($day['accounts'] as $accountId => $row) {
                if ($row['closing'] === null) {
                    continue;
                }
                if (Money::cmp($row['intraday_low'], $row['allowed_floor']) < 0) {
                    return sprintf('račun %s pada ispod dozvoljenog %s', $with->accounts[$accountId]['name'], Carbon::parse($day['date'])->format('d.m.Y'));
                }
                $baseClosing = $baseDay['accounts'][$accountId]['closing'];
                if ($accountId === $payoutAccountId && $baseClosing !== null && Money::cmp($baseClosing, '0') >= 0 && Money::cmp($row['closing'], '0') < 0) {
                    return sprintf('isplata bi napravila novi dug %s', Carbon::parse($day['date'])->format('d.m.Y'));
                }
            }
            if ($day['consolidated'] !== null && Money::cmp(Money::sub($day['consolidated']['available'], $reserve), '0') < 0
                && $baseDay['consolidated'] !== null && Money::cmp(Money::sub($baseDay['consolidated']['available'], $reserve), '0') >= 0) {
                return sprintf('rezerva ne bi bila pokrivena %s', Carbon::parse($day['date'])->format('d.m.Y'));
            }
        }

        return null;
    }

    private function floorToCents(string $amount): string
    {
        $scaled = bcmul($amount, '100', 4);
        $floored = bcdiv($scaled, '1', 0);
        if (str_starts_with($amount, '-') && bccomp(bcmul($floored, '1', 4), $scaled, 4) !== 0) {
            $floored = bcsub($floored, '1', 0);
        }

        return bcdiv($floored, '100', 2);
    }
}
