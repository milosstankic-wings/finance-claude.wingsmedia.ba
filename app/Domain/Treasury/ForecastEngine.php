<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\PlanEvent;
use App\Models\Scenario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Dnevna projekcija po računu i valuti bez novih kreditnih povlačenja (codex 4.3).
 * Polazi od stvarnog stanja računa (AccountBalance), primjenjuje plan događaje po scenariju,
 * poštuje redoslijed knjiženja i rezervacije, i daje konsolidovani pogled u KM po kursu za datum.
 */
class ForecastEngine
{
    public function __construct(
        private readonly AccountBalance $balance,
        private readonly FxConverter $fx,
    ) {}

    /**
     * @param  array{extra_outflow?: array|list<array>, include_inactive?: bool}  $options
     *                                                                             extra_outflow: ['bank_account_id' => int, 'amount' => string, 'date' => 'Y-m-d'] ili lista takvih
     */
    public function project(Organization $organization, Scenario $scenario, Carbon $from, int $horizonDays, array $options = []): Forecast
    {
        $from = $from->copy()->startOfDay();
        $warnings = [];
        $assumptions = $scenario->assumptions ?? [];

        $accounts = BankAccount::query()
            ->where('organization_id', $organization->id)
            ->when(empty($options['include_inactive']), fn ($q) => $q->where('is_active', true))
            ->orderBy('id')
            ->get();

        $accountInfo = [];
        $state = [];
        foreach ($accounts as $account) {
            $snap = $this->balance->snapshot($account, $from);
            $accountInfo[$account->id] = [
                'id' => $account->id,
                'name' => $account->name,
                'currency' => $account->currency,
                'overdraft_limit' => $snap->overdraftLimit,
                'booking_order' => $account->booking_order ?? 'credits_first',
                'start' => $snap->toArray(),
            ];
            if ($snap->netPosition === null) {
                $warnings[] = sprintf('Račun %s nema pouzdan početni saldo (%s)', $account->name, $snap->confidenceNote ?? 'nedostupno');
            }
            // Saldo za projekciju = knjižni saldo − posebno iskazano povlačenje (dug se računa jednom); rezervacije se vode odvojeno.
            $state[$account->id] = [
                'balance' => $snap->netPosition === null ? null : Money::add($snap->netPosition, $snap->reservations),
                'reservations' => $snap->reservations,
                'limit' => $snap->overdraftLimit,
                'order' => $account->booking_order ?? 'credits_first',
                'currency' => $account->currency,
            ];
        }

        [$events, $unassigned, $eventWarnings] = $this->collectEvents($organization, $scenario, $from, $horizonDays, $accounts, $assumptions);
        $warnings = array_merge($warnings, $eventWarnings);

        foreach ($this->normalizeExtraOutflows($options['extra_outflow'] ?? null) as $extra) {
            if (! isset($accountInfo[$extra['bank_account_id']])) {
                $warnings[] = 'Dodatna isplata na nepoznat račun '.$extra['bank_account_id'];

                continue;
            }
            $events[] = [
                'id' => null,
                'title' => 'Simulirana isplata',
                'kind' => 'simulation',
                'amount' => Money::neg(Money::abs($extra['amount'])),
                'currency' => $accountInfo[$extra['bank_account_id']]['currency'],
                'date' => $extra['date'],
                'bank_account_id' => $extra['bank_account_id'],
                'certainty' => 'confirmed',
                'is_probable' => false,
                'partner_id' => null,
                'source_type' => 'simulation',
                'source_id' => null,
                'days_overdue' => 0,
            ];
        }

        // Simulirani događaji s predznakom (nabavka: avans, ostatak, uvozni troškovi, povrat PDV-a).
        foreach (($options['extra_events'] ?? []) as $extra) {
            if (! isset($accountInfo[$extra['bank_account_id']])) {
                $warnings[] = 'Simulirani događaj na nepoznat račun '.$extra['bank_account_id'];

                continue;
            }
            $events[] = [
                'id' => null, 'title' => $extra['title'] ?? 'Simulacija', 'kind' => 'simulation',
                'amount' => Money::round((string) $extra['amount'], 4), 'currency' => $accountInfo[$extra['bank_account_id']]['currency'],
                'date' => Carbon::parse($extra['date'])->toDateString(), 'bank_account_id' => (int) $extra['bank_account_id'],
                'certainty' => $extra['certainty'] ?? 'confirmed', 'is_probable' => false, 'partner_id' => null, 'source_type' => 'simulation', 'source_id' => null, 'days_overdue' => 0,
            ];
        }

        $byDay = [];
        foreach ($events as $event) {
            $byDay[$event['date']][$event['bank_account_id']][] = $event;
        }

        $days = [];
        $consolidation = config('treasury.consolidation_currency', 'BAM');
        for ($i = 0; $i < $horizonDays; $i++) {
            $date = $from->copy()->addDays($i);
            $dateString = $date->toDateString();
            $dayAccounts = [];
            $consolidated = ['opening' => '0.0000', 'inflow' => '0.0000', 'outflow' => '0.0000', 'closing' => '0.0000', 'available' => '0.0000', 'reservations' => '0.0000'];
            $missingFx = [];
            $consolidatedAvailable = true;

            foreach ($accountInfo as $accountId => $info) {
                $s = &$state[$accountId];
                $opening = $s['balance'];
                $inflow = '0.0000';
                $outflow = '0.0000';
                foreach ($byDay[$dateString][$accountId] ?? [] as $event) {
                    if (Money::cmp($event['amount'], '0') >= 0) {
                        $inflow = Money::add($inflow, $event['amount']);
                    } else {
                        $outflow = Money::add($outflow, $event['amount']);
                    }
                }
                if ($opening === null) {
                    $closing = null;
                    $intradayLow = null;
                } else {
                    $closing = Money::add($opening, $inflow, $outflow);
                    // Redoslijed knjiženja u danu: prilivi pa odlivi (uplata u minusu prvo smanjuje dug) ili obrnuto.
                    $intradayLow = $s['order'] === 'debits_first'
                        ? Money::min($opening, Money::add($opening, $outflow), $closing)
                        : Money::min($opening, $closing);
                }
                $reservations = $s['reservations'];
                $available = $closing === null ? null : Money::sub($closing, $reservations);
                $overdraftUsed = $closing === null ? null : Money::max('0', Money::neg($closing));
                $overdraftFree = $overdraftUsed === null ? null : Money::max('0', Money::sub($s['limit'], $overdraftUsed));
                $dayAccounts[$accountId] = [
                    'opening' => $opening,
                    'inflow' => $inflow,
                    'outflow' => $outflow,
                    'closing' => $closing,
                    'intraday_low' => $intradayLow,
                    'reservations' => $reservations,
                    'available' => $available,
                    'overdraft_used' => $overdraftUsed,
                    'overdraft_free' => $overdraftFree,
                    'allowed_floor' => Money::neg($s['limit']),
                ];
                $s['balance'] = $closing;
                unset($s);

                // Konsolidacija u KM: račun sa nulom i bez prometa ne treba kurs.
                $needsRate = ! ($closing !== null && Money::isZero($closing) && Money::isZero($opening ?? '0') && Money::isZero($inflow) && Money::isZero($outflow) && Money::isZero($reservations));
                $rate = $info['currency'] === $consolidation ? '1' : $this->fx->rateToBam($info['currency'], $dateString);
                if ($closing === null) {
                    $consolidatedAvailable = false;

                    continue;
                }
                if ($rate === null) {
                    if ($needsRate) {
                        $consolidatedAvailable = false;
                        $missingFx[] = $info['currency'];
                    }

                    continue;
                }
                $consolidated['opening'] = Money::add($consolidated['opening'], $this->fx->applyRate($opening, $rate));
                $consolidated['inflow'] = Money::add($consolidated['inflow'], $this->fx->applyRate($inflow, $rate));
                $consolidated['outflow'] = Money::add($consolidated['outflow'], $this->fx->applyRate($outflow, $rate));
                $consolidated['closing'] = Money::add($consolidated['closing'], $this->fx->applyRate($closing, $rate));
                $consolidated['reservations'] = Money::add($consolidated['reservations'], $this->fx->applyRate($reservations, $rate));
                $consolidated['available'] = Money::add($consolidated['available'], $this->fx->applyRate($available, $rate));
            }
            $missingFx = array_values(array_unique($missingFx));
            foreach ($missingFx as $cur) {
                $warning = sprintf('Nedostaje kurs %s za %s: konsolidovani pogled nedostupan', $cur, $date->format('d.m.Y'));
                if (! in_array($warning, $warnings, true)) {
                    $warnings[] = $warning;
                }
            }
            $days[] = [
                'date' => $dateString,
                'accounts' => $dayAccounts,
                'consolidated' => $consolidatedAvailable ? $consolidated : null,
                'missing_fx' => $missingFx,
            ];
        }

        return new Forecast(
            from: $from->toDateString(),
            horizonDays: $horizonDays,
            scenarioCode: $scenario->code,
            assumptions: $assumptions,
            accounts: $accountInfo,
            days: $days,
            events: $events,
            unassigned: $unassigned,
            warnings: array_values(array_unique($warnings)),
        );
    }

    /**
     * Skuplja plan događaje za scenarij i primjenjuje pretpostavke scenarija.
     *
     * @return array{0: list<array>, 1: list<array>, 2: list<string>}
     */
    private function collectEvents(Organization $organization, Scenario $scenario, Carbon $from, int $horizonDays, Collection $accounts, array $assumptions): array
    {
        $until = $from->copy()->addDays($horizonDays - 1)->toDateString();
        $includeProbable = $this->assumptionIncludes($assumptions['vjerovatne_obaveze'] ?? 'uključene');
        $includeEstimated = $this->assumptionIncludes($assumptions['procijenjeni_prilivi'] ?? 'uključeni');
        $collectionDelay = (int) ($assumptions['naplata_kasni_dana'] ?? 0);

        $rows = PlanEvent::query()
            ->where('organization_id', $organization->id)
            ->whereIn('status', ['planned', 'overdue'])
            ->where(fn ($q) => $q->whereNull('scenario_id')->orWhere('scenario_id', $scenario->id))
            ->whereDate('expected_on', '<=', $until)
            ->orderBy('expected_on')
            ->orderBy('id')
            ->get();

        $defaults = [];
        foreach ($accounts as $account) {
            if (! isset($defaults[$account->currency]) || ($account->type === 'current' && $defaults[$account->currency]['type'] !== 'current')) {
                $defaults[$account->currency] = ['id' => $account->id, 'type' => $account->type];
            }
        }

        $events = [];
        $unassigned = [];
        $warnings = [];
        foreach ($rows as $row) {
            $isInflow = Money::cmp($row->amount, '0') > 0;
            if ($row->is_probable && ! $includeProbable) {
                continue;
            }
            if ($row->certainty === 'estimated' && $isInflow && ! $includeEstimated) {
                continue;
            }
            $date = Carbon::parse($row->expected_on);
            if ($row->kind === 'receivable' && $collectionDelay > 0) {
                $date = $date->addDays($collectionDelay);
            }
            // Dospjelo neplaćeno i sve što je prije početka horizonta ide u prvi dan (codex 4.3).
            if ($date->lt($from)) {
                $date = $from->copy();
            }
            if ($date->toDateString() > $until) {
                continue;
            }
            $accountId = $row->bank_account_id;
            if ($accountId !== null && ! $accounts->contains('id', $accountId)) {
                $accountId = null;
            }
            if ($accountId === null) {
                $accountId = $defaults[$row->currency]['id'] ?? null;
            }
            $event = [
                'id' => $row->id,
                'title' => $row->title,
                'kind' => $row->kind,
                'amount' => (string) $row->amount,
                'currency' => $row->currency,
                'date' => $date->toDateString(),
                'bank_account_id' => $accountId,
                'certainty' => $row->certainty,
                'is_probable' => (bool) $row->is_probable,
                'partner_id' => $row->partner_id,
                'source_type' => $row->source_type,
                'source_id' => $row->source_id,
                'days_overdue' => (int) $row->days_overdue,
            ];
            if ($accountId === null) {
                $unassigned[] = $event;
                // Upozorenja vide svi koji vide plan: plate i vlasnički tokovi bez naziva i iznosa.
                $sensitive = in_array($row->kind, [...\App\Domain\Access\Scope::SENSITIVE_PLAN_KINDS_PAYROLL, ...\App\Domain\Access\Scope::SENSITIVE_PLAN_KINDS_OWNER], true);
                $warnings[] = $sensitive
                    ? sprintf('Osjetljiva stavka plana u %s nema račun u toj valuti: nije u projekciji', $row->currency)
                    : sprintf('Događaj „%s“ (%s %s) nema račun u toj valuti: nije u projekciji', $row->title, Money::format($row->amount, null), $row->currency);

                continue;
            }
            $events[] = $event;
        }

        return [$events, $unassigned, $warnings];
    }

    private function assumptionIncludes(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $v = mb_strtolower(trim((string) $value));

        return $v === '' || str_starts_with($v, 'uklj') || $v === 'da' || $v === 'true' || $v === '1';
    }

    /** @return list<array{bank_account_id: int, amount: string, date: string}> */
    private function normalizeExtraOutflows(mixed $extra): array
    {
        if (! $extra) {
            return [];
        }
        $list = isset($extra['bank_account_id']) ? [$extra] : $extra;
        $out = [];
        foreach ($list as $item) {
            $out[] = [
                'bank_account_id' => (int) $item['bank_account_id'],
                'amount' => (string) $item['amount'],
                'date' => Carbon::parse($item['date'])->toDateString(),
            ];
        }

        return $out;
    }
}
