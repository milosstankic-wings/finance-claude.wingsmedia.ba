<?php

namespace App\Domain\Banking;

use App\Domain\Money\Money;
use App\Models\BankAccount;
use App\Models\CreditFacility;
use App\Models\Statement;
use App\Models\Transaction;

/**
 * Kreditni limit nije novac (codex 4.2). Po računu: knjižni saldo, vlastita sredstva = max(0, saldo),
 * dug = max(0, −saldo) ili zasebno iskazano povlačenje (nikad oba), slobodno prekoračenje = limit − dug.
 */
class CreditPosition
{
    /**
     * @return array{
     *   account_id:int, name:string, currency:string, as_of:string,
     *   book_balance:?string, own_funds:?string, debt:?string, limit:string, free_overdraft:?string,
     *   reservations:string, available_own_funds:?string, balance_source:string, last_statement_date:?string
     * }
     */
    public function forAccount(BankAccount $account, ?string $asOf = null): array
    {
        $asOf ??= now()->toDateString();
        [$balance, $source, $lastStatementDate] = $this->bookBalance($account, $asOf);

        $limit = Money::add($account->overdraft_limit ?? '0');
        $drawnSeparately = '0.0000';
        foreach ($account->creditFacilities()->where('type', 'overdraft')->get() as $facility) {
            $limit = Money::max($limit, $facility->limit_amount);
            $drawnSeparately = Money::max($drawnSeparately, $facility->drawn_amount ?? '0');
        }

        // Izvod je noviji i tačniji od ručno upisanog limita i povučenog iznosa.
        $statement = $lastStatementDate === null ? null : Statement::where('bank_account_id', $account->id)->where('status', 'accepted')
            ->whereDate('statement_date', $lastStatementDate)->whereNotNull('closing_balance')->orderByDesc('id')->first();
        $limit = $statement?->credit_limit ?? $limit;
        $drawnSeparately = $statement?->credit_drawn ?? $drawnSeparately;

        $reservations = Money::add(...$account->cardReservations()
            ->whereNull('settled_transaction_id')
            ->whereDate('reserved_on', '<=', $asOf)
            ->pluck('amount')->all());

        if ($balance === null) {
            return [
                'account_id' => $account->id, 'name' => $account->name, 'currency' => $account->currency, 'as_of' => $asOf,
                'book_balance' => null, 'own_funds' => null, 'debt' => null, 'limit' => $limit, 'free_overdraft' => null,
                'reservations' => $reservations, 'available_own_funds' => null, 'balance_source' => 'unavailable',
                'last_statement_date' => $lastStatementDate,
            ];
        }

        $negative = Money::cmp($balance, '0') < 0;
        // Dug se računa jednom: ako je saldo u minusu, dug je −saldo; ako banka iskazuje saldo 0 i posebno povlačenje, dug je povlačenje.
        $debt = $negative ? Money::neg($balance) : $drawnSeparately;
        $own = $negative ? '0.0000' : Money::add($balance);
        $free = Money::max('0', Money::sub($limit, $debt));
        $availableOwn = Money::max('0', Money::sub($own, $reservations));

        return [
            'account_id' => $account->id, 'name' => $account->name, 'currency' => $account->currency, 'as_of' => $asOf,
            'book_balance' => $balance, 'own_funds' => $own, 'debt' => $debt, 'limit' => $limit, 'free_overdraft' => $free,
            'reservations' => $reservations, 'available_own_funds' => $availableOwn, 'balance_source' => $source,
            'last_statement_date' => $lastStatementDate,
        ];
    }

    /**
     * Knjižni saldo: završno stanje posljednjeg prihvaćenog izvoda do datuma + gotovinske transakcije poslije njega;
     * bez izvoda: početno stanje računa + transakcije poslije datuma početnog stanja; bez ičega: null (nije nula).
     *
     * @return array{0:?string, 1:string, 2:?string}
     */
    public function bookBalance(BankAccount $account, string $asOf): array
    {
        $statement = Statement::query()
            ->where('bank_account_id', $account->id)
            ->where('status', 'accepted')
            ->whereNotNull('closing_balance')
            ->whereDate('statement_date', '<=', $asOf)
            ->orderByDesc('statement_date')
            ->orderByDesc('id')
            ->first();
        if ($statement !== null) {
            $after = Transaction::query()
                ->where('bank_account_id', $account->id)
                ->where('source_type', '!=', 'statement')
                ->whereDate('booked_on', '>', $statement->statement_date->toDateString())
                ->whereDate('booked_on', '<=', $asOf)
                ->pluck('amount')->all();

            return [Money::add($statement->closing_balance, ...$after), 'statement', $statement->statement_date->toDateString()];
        }
        if ($account->opening_balance !== null && $account->opening_balance_date !== null) {
            $after = Transaction::query()
                ->where('bank_account_id', $account->id)
                ->whereDate('booked_on', '>', $account->opening_balance_date->toDateString())
                ->whereDate('booked_on', '<=', $asOf)
                ->pluck('amount')->all();

            return [Money::add($account->opening_balance, ...$after), 'opening_balance', null];
        }

        return [null, 'unavailable', null];
    }

    /**
     * Ukupan bankarski dug organizacije u KM: prekoračenja po računima + revolving/dugoročni krediti iz credit_facilities
     * koji nisu vezani za račun (vezani se već broje kroz saldo računa).
     *
     * @return array{total_debt_bam:?string, items:list<array{name:string,type:string,debt:string,currency:string,debt_bam:?string}>, unavailable:bool}
     */
    public function organizationDebt(int $organizationId, ?string $asOf = null): array
    {
        $asOf ??= now()->toDateString();
        $fx = new FxConverter();
        $items = [];
        $total = '0.0000';
        $unavailable = false;
        foreach (BankAccount::where('organization_id', $organizationId)->where('is_active', true)->get() as $account) {
            $pos = $this->forAccount($account, $asOf);
            if ($pos['debt'] === null) {
                $unavailable = true;

                continue;
            }
            if (Money::cmp($pos['debt'], '0') > 0) {
                $bam = $fx->toBam($pos['debt'], $account->currency, $asOf)['amount_bam'];
                $items[] = ['name' => $account->name, 'type' => 'overdraft', 'debt' => $pos['debt'], 'currency' => $account->currency, 'debt_bam' => $bam];
                $bam === null ? $unavailable = true : $total = Money::add($total, $bam);
            }
        }
        foreach (CreditFacility::where('organization_id', $organizationId)->whereNull('bank_account_id')->get() as $facility) {
            $bam = $fx->toBam($facility->drawn_amount ?? '0', $facility->currency ?? 'BAM', $asOf)['amount_bam'];
            $items[] = ['name' => $facility->name, 'type' => $facility->type, 'debt' => Money::add($facility->drawn_amount ?? '0'), 'currency' => $facility->currency, 'debt_bam' => $bam];
            $bam === null ? $unavailable = true : $total = Money::add($total, $bam);
        }

        return ['total_debt_bam' => $unavailable && $items === [] ? null : $total, 'items' => $items, 'unavailable' => $unavailable];
    }
}
