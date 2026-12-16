<?php

namespace App\Domain\Banking\Parsers;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\Dto\StatementLineDraft;
use App\Domain\Money\Money;

/**
 * Izvoz prometa iz e-bankinga u CSV, bez zaglavlja kolona (viđen jedan primjer, samples/private/73.csv).
 *
 * POTVRĐENO na primjeru (7 redova):
 * - prvi red: 3 kolone: broj (vjerovatno računa ili klijenta), datum od, datum do; datumi u obliku
 *   „Fri Apr 10 00:00:00 CEST 2026“ (Java Date.toString);
 * - ostali redovi: 15 kolona (jedan red ima 17 zbog zareza u nazivu bez navodnika? ne: nazivi su pod navodnicima,
 *   17 kolona je zabilježeno kao odstupanje): 0 ID transakcije, 1 datum knjiženja, 2 datum valute, 3 iznos, 4 iznos
 *   (isti), 5 opis/svrha, 6 banka partnera (popunjeno samo kod odliva ka banci), 7 račun partnera, 8 prazno,
 *   9 naziv partnera, 10 banka partnera, 11 referenca (= ID), 12 naziv partnera (ponovljen), 13 D/C smjer, 14 referenca 2.
 * - iznos s tačkom kao decimalnim separatorom, bez hiljada.
 *
 * PRETPOSTAVKE: nema broja izvoda ni stanja, pa se broj izvoda gradi iz perioda („CSV-gggg-mm-dd_gggg-mm-dd“),
 * a kontrole stanja se preskaču uz upozorenje. Nepoznate kolone idu u raw.
 */
final class GenericEbankingCsv implements StatementParser
{
    public function name(): string
    {
        return 'generic_ebanking_csv_v1';
    }

    public function supports(string $text, array $meta): bool
    {
        $first = strtok(str_replace("\r\n", "\n", $text), "\n");
        if ($first === false) {
            return false;
        }
        $cols = str_getcsv($first, ',', '"', '\\');

        return count($cols) === 3 && $this->javaDate($cols[1]) !== null && $this->javaDate($cols[2]) !== null;
    }

    public function parse(string $text, array $meta): StatementDraft
    {
        $text = str_replace("\r\n", "\n", $text);
        $rows = array_values(array_filter(explode("\n", $text), fn ($l) => trim($l) !== ''));
        $header = str_getcsv($rows[0], ',', '"', '\\');
        $draft = new StatementDraft(parser: $this->name());
        $draft->accountNumber = trim($header[0]);
        $draft->periodFrom = $this->javaDate($header[1]);
        $draft->periodTo = $this->javaDate($header[2]);
        $draft->statementDate = $draft->periodTo;
        $draft->statementNumber = 'CSV-'.$draft->periodFrom.'_'.$draft->periodTo;
        $draft->warnings[] = 'CSV izvoz nema broj izvoda ni početno/završno stanje: kontrole stanja nisu moguće.';
        $draft->currency = $meta['currency'] ?? null;
        if ($draft->currency === null) {
            $draft->warnings[] = 'CSV izvoz ne sadrži valutu: uzima se valuta računa na koji se uvozi.';
        }

        $lineNo = 0;
        foreach (array_slice($rows, 1) as $row) {
            $c = str_getcsv($row, ',', '"', '\\');
            if (count($c) < 15) {
                $draft->warnings[] = 'Red sa '.count($c).' kolona preskočen: '.mb_substr($row, 0, 60);

                continue;
            }
            if (count($c) > 15) {
                $draft->warnings[] = 'Red sa '.count($c).' kolona (očekivano 15): višak kolona sačuvan u raw.';
            }
            $amount = Money::parse(str_replace(',', '.', trim($c[3])));
            $direction = strtoupper(trim($c[13]));
            $lineNo++;
            $draft->lines[] = new StatementLineDraft(
                bookingDate: $this->javaDate($c[1]),
                valueDate: $this->javaDate($c[2]),
                bankReference: trim($c[0]) ?: null,
                counterpartyName: trim($c[9]) ?: (trim($c[6]) ?: null),
                counterpartyAccount: trim($c[7]) ?: null,
                counterpartyBank: trim($c[10]) ?: (trim($c[6]) ?: null),
                description: trim($c[5]) ?: null,
                paymentReference: trim($c[14]) !== '' && trim($c[14]) !== trim($c[0]) ? trim($c[14]) : null,
                debit: $direction === 'D' ? $amount : '0.0000',
                credit: $direction === 'C' ? $amount : '0.0000',
                raw: ['columns' => $c, 'direction' => $direction, 'line_no' => $lineNo],
            );
            if ($direction !== 'D' && $direction !== 'C') {
                $draft->warnings[] = "Nepoznat smjer '$direction' u redu $lineNo: iznos ostavljen kao 0.";
            }
            if ($amount === null) {
                $draft->warnings[] = "Nečitljiv iznos u redu $lineNo.";
            }
        }

        $draft->totalDebit = Money::add(...array_map(fn ($l) => $l->debit ?? '0', $draft->lines));
        $draft->totalCredit = Money::add(...array_map(fn ($l) => $l->credit ?? '0', $draft->lines));

        return $draft;
    }

    /** „Fri Apr 10 00:00:00 CEST 2026“ → 2026-04-10 */
    private function javaDate(?string $value): ?string
    {
        if ($value === null || ! preg_match('/^[A-Z][a-z]{2} ([A-Z][a-z]{2}) (\d{1,2}) \d{2}:\d{2}:\d{2} [A-Z]{2,5} (\d{4})$/', trim($value), $m)) {
            return null;
        }
        $month = array_search($m[1], ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'], true);
        if ($month === false) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', (int) $m[3], $month + 1, (int) $m[2]);
    }
}
