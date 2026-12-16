<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use App\Domain\Settings\Settings;
use App\Models\BankAccount;
use App\Models\CardReservation;
use App\Models\CreditFacility;
use App\Models\Statement;
use App\Models\Transaction;
use Illuminate\Support\Carbon;

/**
 * Stanje računa na dan. Namjerno izolovano: kad grana Banking dobije vlastiti servis salda, mijenja se samo ova klasa.
 *
 * Saldo = početno stanje na opening_balance_date + zbir transakcija knjiženih poslije tog datuma do uključivo $asOf.
 * Kreditni limit nije novac (codex 4.2): vlastita sredstva su max(0, saldo), dug se računa jednom.
 */
class AccountBalance
{
    public function __construct(private readonly Settings $settings) {}

    public function snapshot(BankAccount $account, Carbon $asOf): BalanceSnapshot
    {
        $asOfDate = $asOf->toDateString();
        $book = $this->bookBalance($account, $asOf);

        $facility = $this->overdraftFacility($account);
        $limit = Money::max($account->overdraft_limit ?? '0', $facility?->limit_amount ?? '0');

        $usedFromBalance = $book !== null && Money::cmp($book, '0') < 0 ? Money::abs($book) : '0';
        $separateDrawn = '0';
        if (Money::isZero($usedFromBalance) && $facility && Money::cmp($facility->drawn_amount, '0') > 0) {
            // Banka iskazuje saldo nula (ili pozitivan) i posebno povlačenje: dug je povlačenje, ne zbir oba.
            $separateDrawn = (string) $facility->drawn_amount;
        }
        $used = Money::isZero($usedFromBalance) ? $separateDrawn : $usedFromBalance;
        $free = Money::max('0', Money::sub($limit, $used));

        $reservations = $this->reservations($account, $asOf);
        $own = $book === null ? null : Money::max('0', $book);
        $net = $book === null ? null : Money::sub(Money::sub($book, $separateDrawn), $reservations);

        $lastStatement = $this->lastStatementDate($account);
        [$confidence, $note] = $this->confidence($account, $asOf, $book, $lastStatement);

        return new BalanceSnapshot(
            bankAccountId: $account->id,
            currency: $account->currency,
            asOf: $asOfDate,
            bookBalance: $book,
            ownFunds: $own,
            overdraftUsed: $used,
            overdraftLimit: $limit,
            overdraftFree: $free,
            reservations: $reservations,
            netPosition: $net,
            lastStatementDate: $lastStatement,
            confidence: $confidence,
            confidenceNote: $note,
        );
    }

    /** Knjižni saldo na dan; null ako račun nema početno stanje (nedostupno nije nula). */
    public function bookBalance(BankAccount $account, Carbon $asOf): ?string
    {
        if ($account->opening_balance === null || $account->opening_balance_date === null) {
            return null;
        }
        $openingDate = Carbon::parse($account->opening_balance_date)->toDateString();
        if ($asOf->toDateString() < $openingDate) {
            return null;
        }
        $movements = Transaction::query()
            ->where('bank_account_id', $account->id)
            ->whereDate('booked_on', '>', $openingDate)
            ->whereDate('booked_on', '<=', $asOf->toDateString())
            ->pluck('amount');

        return Money::add((string) $account->opening_balance, ...$movements->all());
    }

    public function ownFunds(BankAccount $account, Carbon $asOf): ?string
    {
        $book = $this->bookBalance($account, $asOf);

        return $book === null ? null : Money::max('0', $book);
    }

    public function overdraftUsed(BankAccount $account, Carbon $asOf): string
    {
        return $this->snapshot($account, $asOf)->overdraftUsed;
    }

    public function overdraftFree(BankAccount $account, Carbon $asOf): string
    {
        return $this->snapshot($account, $asOf)->overdraftFree;
    }

    /** Nepodmirene rezervacije kartica do datuma. Podmirena rezervacija je već u transakcijama, pa se ne oduzima dvaput. */
    public function reservations(BankAccount $account, Carbon $asOf): string
    {
        $amounts = CardReservation::query()
            ->where('bank_account_id', $account->id)
            ->whereNull('settled_transaction_id')
            ->whereDate('reserved_on', '<=', $asOf->toDateString())
            ->pluck('amount');

        return Money::add(...$amounts->all());
    }

    /** Datum posljednjeg prihvaćenog izvoda; null ako ga nema. */
    public function lastStatementDate(BankAccount $account): ?string
    {
        $max = Statement::query()
            ->where('bank_account_id', $account->id)
            ->where('status', 'accepted')
            ->max('statement_date');

        return $max ? Carbon::parse($max)->toDateString() : null;
    }

    /** Dozvoljena starost izvoda: veća od opšte postavke i očekivanog intervala izvoda za račun. */
    public function maxStatementAgeDays(BankAccount $account): int
    {
        $setting = (int) $this->settings->get(Settings::STATEMENT_MAX_AGE_DAYS, $account->organization_id);

        return max($setting, (int) ($account->expected_statement_interval_days ?? 1));
    }

    /** @return array{0: string, 1: ?string} */
    private function confidence(BankAccount $account, Carbon $asOf, ?string $book, ?string $lastStatement): array
    {
        if ($book === null) {
            return [BalanceSnapshot::CONFIDENCE_MISSING, 'Račun nema početno stanje'];
        }
        if ($lastStatement === null) {
            return [BalanceSnapshot::CONFIDENCE_MISSING, 'Nema prihvaćenog izvoda'];
        }
        $age = Carbon::parse($lastStatement)->diffInDays($asOf, false);
        $maxAge = $this->maxStatementAgeDays($account);
        if ($age > $maxAge) {
            return [BalanceSnapshot::CONFIDENCE_STALE, sprintf('Posljednji izvod %s je stariji od %d dana', Carbon::parse($lastStatement)->format('d.m.Y'), $maxAge)];
        }

        return [BalanceSnapshot::CONFIDENCE_OK, null];
    }

    private function overdraftFacility(BankAccount $account): ?CreditFacility
    {
        return CreditFacility::query()
            ->where('bank_account_id', $account->id)
            ->whereIn('type', ['overdraft', 'revolving'])
            ->orderByDesc('as_of')
            ->first();
    }
}
