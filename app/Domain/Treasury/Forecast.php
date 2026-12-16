<?php

namespace App\Domain\Treasury;

/**
 * Rezultat projekcije. Svi iznosi su decimalni stringovi; null znači nedostupno.
 *
 * accounts: [bankAccountId => ['id','name','currency','overdraft_limit','booking_order','start' => BalanceSnapshot::toArray()]]
 * days: lista, svaki dan:
 *   ['date' => 'Y-m-d',
 *    'accounts' => [bankAccountId => ['opening','inflow','outflow','closing','intraday_low','reservations','available','overdraft_used','overdraft_free','allowed_floor']],
 *    'consolidated' => ['opening','inflow','outflow','closing','available','reservations'] ili null kad nedostaje kurs,
 *    'missing_fx' => ['USD', ...]]
 * events: primijenjeni događaji: ['id','title','kind','amount','currency','date','bank_account_id','certainty','is_probable','partner_id','source_type','source_id','days_overdue']
 * unassigned: događaji bez računa (prikaz „nedostupno“ uz upozorenje)
 * warnings: lista stringova
 */
final class Forecast
{
    public function __construct(
        public readonly string $from,
        public readonly int $horizonDays,
        public readonly string $scenarioCode,
        public readonly array $assumptions,
        public readonly array $accounts,
        public readonly array $days,
        public readonly array $events,
        public readonly array $unassigned,
        public readonly array $warnings,
    ) {}

    public function day(string $date): ?array
    {
        foreach ($this->days as $day) {
            if ($day['date'] === $date) {
                return $day;
            }
        }

        return null;
    }

    public function firstDay(): ?array
    {
        return $this->days[0] ?? null;
    }

    public function lastDay(): ?array
    {
        return $this->days[count($this->days) - 1] ?? null;
    }

    /** Svi računi imaju pouzdan početni saldo. */
    public function startIsReliable(): bool
    {
        foreach ($this->accounts as $account) {
            if (($account['start']['confidence'] ?? 'missing') !== BalanceSnapshot::CONFIDENCE_OK || $account['start']['bookBalance'] === null) {
                return false;
            }
        }

        return true;
    }

    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'horizon_days' => $this->horizonDays,
            'scenario' => $this->scenarioCode,
            'assumptions' => $this->assumptions,
            'accounts' => $this->accounts,
            'days' => $this->days,
            'events' => $this->events,
            'unassigned' => $this->unassigned,
            'warnings' => $this->warnings,
        ];
    }
}
