<?php

namespace App\Domain\Banking;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Money\Money;
use App\Models\BankAccount;
use App\Models\Statement;

/**
 * Kontrole izvoda (codex 4.2): početno + potražuje − duguje = završno; zbir stavki = zbir izvoda;
 * redni broj = prethodni + 1; početno = prethodno završno. Greške se izdvajaju, ne popravljaju.
 *
 * Svaki rezultat: {code, ok, message, expected, actual}. ok=null znači da kontrola nije bila moguća (nedostaje ulaz).
 */
class StatementControls
{
    /** @return list<array{code:string, ok:?bool, message:string, expected:?string, actual:?string}> */
    public function run(StatementDraft $draft, BankAccount $account, ?Statement $previous): array
    {
        $results = [];
        foreach (['openingBalance', 'closingBalance', 'totalDebit', 'totalCredit'] as $prop) {
            if ($draft->$prop !== null) {
                $draft->$prop = Money::add($draft->$prop);
            }
        }
        $linesDebit = Money::add(...array_map(fn ($l) => $l->debit ?? '0', $draft->lines));
        $linesCredit = Money::add(...array_map(fn ($l) => $l->credit ?? '0', $draft->lines));
        $unreadable = count(array_filter($draft->lines, fn ($l) => $l->debit === null || $l->credit === null));

        $results[] = $unreadable === 0
            ? $this->ok('amounts_readable', 'Svi iznosi stavki su pročitani.')
            : $this->fail('amounts_readable', "$unreadable stavki ima nečitljiv iznos.", '0', (string) $unreadable);

        if ($draft->openingBalance !== null && $draft->closingBalance !== null) {
            $expected = Money::sub(Money::add($draft->openingBalance, $linesCredit), $linesDebit);
            $results[] = Money::cmp($expected, $draft->closingBalance) === 0
                ? $this->ok('balance_equation', 'Početno + potražuje − duguje = završno.')
                : $this->fail('balance_equation', 'Početno + potražuje − duguje ≠ završno.', $expected, $draft->closingBalance);
        } else {
            $results[] = $this->skip('balance_equation', 'Nema početnog ili završnog stanja: jednačina stanja nije provjerena.');
        }

        if ($draft->totalDebit !== null) {
            $results[] = Money::cmp($linesDebit, $draft->totalDebit) === 0
                ? $this->ok('lines_sum_debit', 'Zbir dugovnih stavki odgovara izvodu.')
                : $this->fail('lines_sum_debit', 'Zbir dugovnih stavki ≠ ukupno duguje na izvodu.', $draft->totalDebit, $linesDebit);
        } else {
            $results[] = $this->skip('lines_sum_debit', 'Izvod nema ukupno duguje.');
        }
        if ($draft->totalCredit !== null) {
            $results[] = Money::cmp($linesCredit, $draft->totalCredit) === 0
                ? $this->ok('lines_sum_credit', 'Zbir potražnih stavki odgovara izvodu.')
                : $this->fail('lines_sum_credit', 'Zbir potražnih stavki ≠ ukupno potražuje na izvodu.', $draft->totalCredit, $linesCredit);
        } else {
            $results[] = $this->skip('lines_sum_credit', 'Izvod nema ukupno potražuje.');
        }

        if ($previous !== null && ctype_digit((string) $draft->statementNumber) && ctype_digit((string) $previous->statement_number)) {
            $expectedNo = (string) ((int) $previous->statement_number + 1);
            $results[] = $expectedNo === (string) (int) $draft->statementNumber
                ? $this->ok('sequence_number', 'Redni broj izvoda je prethodni + 1.')
                : $this->fail('sequence_number', 'Redni broj izvoda nije prethodni + 1: nedostaje izvod ili je redoslijed pogrešan.', $expectedNo, (string) $draft->statementNumber);
        } elseif ($previous === null) {
            $results[] = $this->skip('sequence_number', 'Prvi izvod za ovaj račun i godinu: redni broj nije provjeren.');
        } else {
            $results[] = $this->skip('sequence_number', 'Broj izvoda nije numerički: redoslijed nije provjeren.');
        }

        if ($previous !== null && $previous->closing_balance !== null && $draft->openingBalance !== null) {
            $results[] = Money::cmp($previous->closing_balance, $draft->openingBalance) === 0
                ? $this->ok('opening_matches_previous', 'Početno stanje = završno stanje prethodnog izvoda.')
                : $this->fail('opening_matches_previous', 'Početno stanje ≠ završno stanje prethodnog izvoda.', $previous->closing_balance, $draft->openingBalance);
        } elseif ($previous === null && $account->opening_balance !== null && $draft->openingBalance !== null
            && $account->opening_balance_date !== null && $draft->statementDate !== null) {
            $results[] = $this->skip('opening_matches_previous', 'Prvi izvod: početno stanje računa upisano u postavkama nije poređeno automatski.');
        } else {
            $results[] = $this->skip('opening_matches_previous', 'Nema prethodnog izvoda ili početnog stanja: veza stanja nije provjerena.');
        }

        if ($draft->currency !== null && $draft->currency !== $account->currency) {
            $results[] = $this->fail('currency_matches_account', 'Valuta izvoda ≠ valuta računa.', $account->currency, $draft->currency);
        } else {
            $results[] = $this->ok('currency_matches_account', 'Valuta izvoda odgovara računu.');
        }

        return $results;
    }

    /**
     * Automatsko prihvatanje traži da su jednačina stanja i zbirovi stvarno provjereni (ne samo preskočeni);
     * redni broj i veza s prethodnim smiju biti preskočeni (prvi izvod).
     *
     * @param list<array{code:string, ok:?bool}> $results
     */
    public static function autoAcceptable(array $results): bool
    {
        if (! self::allPassed($results)) {
            return false;
        }
        $byCode = array_column($results, 'ok', 'code');
        foreach (['amounts_readable', 'balance_equation', 'lines_sum_debit', 'lines_sum_credit'] as $code) {
            if (($byCode[$code] ?? null) !== true) {
                return false;
            }
        }

        return true;
    }

    /** @param list<array{ok:?bool}> $results */
    public static function allPassed(array $results): bool
    {
        foreach ($results as $r) {
            if ($r['ok'] === false) {
                return false;
            }
        }

        return true;
    }

    private function ok(string $code, string $message): array
    {
        return ['code' => $code, 'ok' => true, 'message' => $message, 'expected' => null, 'actual' => null];
    }

    private function fail(string $code, string $message, ?string $expected, ?string $actual): array
    {
        return ['code' => $code, 'ok' => false, 'message' => $message, 'expected' => $expected, 'actual' => $actual];
    }

    private function skip(string $code, string $message): array
    {
        return ['code' => $code, 'ok' => null, 'message' => $message, 'expected' => null, 'actual' => null];
    }
}
