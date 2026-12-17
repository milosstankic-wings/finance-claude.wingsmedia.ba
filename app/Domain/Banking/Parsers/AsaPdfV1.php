<?php

namespace App\Domain\Banking\Parsers;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\Dto\StatementLineDraft;
use App\Domain\Money\Money;

/**
 * ASA Banka d.d. Sarajevo (računi 134…), dnevni PDF izvod.
 *
 * POTVRĐENO na dva stvarna višestranična izvoda (14. i 15.12.2026):
 * - svaka stavka završava redom „Datum:“; redni broj, naziv i iznos mogu biti u susjednim redovima;
 * - duguje i potražuje se razlikuju samo po koloni; zbirovi i broj stavki na izvodu to provjeravaju;
 * - provizija banke i promet po kreditu nemaju račun ni naziv druge strane;
 * - devizni izvod (EUR, USD): isti račun za obje valute, valuta je u zaglavlju i uz svaki iznos; potvrđeno na 29 izvoda iz 2026;
 * - račun se svaki dan zatvara prenosom na okvirni kredit: knjižno stanje je 0,00, a dug je odobreno − neiskorišćeno prekoračenje.
 */
final class AsaPdfV1 implements StatementParser
{
    private const AMOUNT = '-?[0-9]{1,3}(?:,[0-9]{3})*\.[0-9]{2}';

    private const SUMMARY = ['Prethodno stanje:' => 'opening', 'Ukupno stavki duguje:' => 'debit', 'Ukupno stavki potražuje:' => 'credit',
        'Novo stanje:' => 'closing', 'Raspoloživo stanje' => 'available', 'Neiskorišćeno prekoračenje:' => 'unused', 'Odobreno prekoračenje:' => 'limit'];

    public function name(): string
    {
        return 'asa_pdf_v1';
    }

    public function supports(string $text, array $meta): bool
    {
        return preg_match('/IZVOD BROJ\s+\d+/u', $text) === 1 && preg_match('/Račun:\s*134-\d{3}-\d{8}-\d{2}/u', $text) === 1;
    }

    public function parse(string $text, array $meta): StatementDraft
    {
        $text = str_replace(["\r\n", "\f"], ["\n", "\n"], $text);
        $draft = new StatementDraft(bankCode: 'asa', parser: $this->name());
        if (preg_match('/IZVOD BROJ\s+(\d+)/u', $text, $m)) {
            $draft->statementNumber = $m[1];
        }
        if (preg_match('/\bod:\s*(\d{2})\.(\d{2})\.(\d{4})/iu', $text, $m)) {
            $draft->statementDate = "$m[3]-$m[2]-$m[1]";
        }
        if (preg_match('/Račun:\s*(134-\d{3}-\d{8}-\d{2})/u', $text, $m)) {
            $draft->accountNumber = $m[1];
        }
        if ($draft->statementNumber === null || $draft->statementDate === null || $draft->accountNumber === null) {
            throw new ParseException('ASA izvod: nedostaje broj izvoda, datum ili račun u zaglavlju.');
        }

        if (preg_match('/DEVIZNI IZVOD/u', $text)) {
            return $this->parseForeign($draft, $text);
        }

        [$table, $summary] = array_pad(preg_split('/^.*Dug\.promet\s+Pot\.promet.*$/mu', $text, 2), 2, '');
        $counts = $this->summary($draft, explode("\n", $summary));

        $inTable = false;
        $creditFrom = 0;
        $block = [];
        foreach (explode("\n", $table) as $line) {
            if (preg_match('/^(.*Duguje)(\s+Potražuje)\s*$/u', $line, $m)) {
                $inTable = true;
                $creditFrom = mb_strlen($m[1]) + intdiv(mb_strlen($m[2]), 2);

                continue;
            }
            if (preg_match('/^\s*\.(\s|$)/u', $line)) {
                $inTable = false; // podnožje i zaglavlje sljedeće stranice
            }
            if (! $inTable || trim($line) === '') {
                continue;
            }
            $block[] = $line;
            if (preg_match('/^\s*Datum:/u', $line)) {
                $draft->lines[] = $this->line($block, $creditFrom, $draft);
                $block = [];
            }
        }
        if ($block !== []) {
            $draft->warnings[] = 'Posljednja stavka nema datum i nije pročitana.';
        }
        $this->checkCounts($draft, $counts);

        return $draft;
    }

    private function parseForeign(StatementDraft $draft, string $text): StatementDraft
    {
        if (! preg_match('/Valuta:\s*([A-Z]{3})\b/u', $text, $m)) {
            throw new ParseException('ASA devizni izvod: nedostaje valuta u zaglavlju.');
        }
        $draft->currency = $m[1];
        [$table, $summary] = array_pad(preg_split('/^.*UKUPNO ZA IZVOD.*$/mu', $text, 2), 2, '');
        $counts = $this->summary($draft, explode("\n", $summary));
        $creditFrom = null;
        $line = null;
        $name = $purpose = [];
        $flush = function () use (&$line, &$name, &$purpose, $draft): void {
            if ($line !== null) {
                $line->counterpartyName = implode(' ', $name) ?: null;
                $line->description = trim(implode(' ', $purpose), ' /') ?: null;
                $draft->lines[] = $line;
            }
            $line = null;
            $name = $purpose = [];
        };
        foreach (explode("\n", $table) as $row) {
            if (preg_match('/^(.*Duguje)(\s+Potražuje)\s*$/u', $row, $m)) {
                $creditFrom = mb_strlen($m[1]) + intdiv(mb_strlen($m[2]), 2);

                continue;
            }
            if ($creditFrom === null || trim($row) === '') {
                continue;
            }
            if (preg_match('/^\s*(\d+)\.\s{2,}(\S+(?: \S+)*)/u', $row, $m)) {
                $flush();
                $line = new StatementLineDraft(bookingDate: $draft->statementDate, valueDate: $draft->statementDate, raw: ['line_no' => (int) $m[1], 'currency' => $draft->currency]);
                $name[] = $m[2];
            }
            if ($line === null) {
                continue;
            }
            if ($line->debit === null && preg_match('/(?<=\s)('.self::AMOUNT.')\s+'.$draft->currency.'\s*$/u', $row, $m)) {
                $isCredit = mb_strlen(rtrim($row)) > $creditFrom + 4; // oznaka valute je desno od kolone
                $line->debit = $isCredit ? '0.0000' : Money::parse($m[1]);
                $line->credit = $isCredit ? Money::parse($m[1]) : '0.0000';
            } elseif (preg_match('/^\s*Nalog:\s*(\S+)/u', $row, $m)) {
                $line->bankReference = $m[1];
            } elseif (preg_match('/^\s*\/(.+)$/u', $row, $m) || ($purpose !== [] && ! preg_match('/^\s*\.?\s*$/u', $row) && preg_match('/^\s+(\S.*)$/u', $row, $m))) {
                $purpose[] = trim(preg_replace('/\s+/u', ' ', $m[1]));
            } elseif (preg_match('/^\s*\d{2}-\d{2}-\d{2}\s+(\S.*?)\$\$\$/u', $row, $m)) {
                $line->raw['payment_note'] = $m[1];
            }
            if ($line->counterpartyAccount === null && preg_match('/R\.kor:\s*([A-Z0-9]+)/u', $row, $m)) {
                $line->counterpartyAccount = $m[1];
            }
        }
        $flush();
        $this->checkCounts($draft, $counts);

        return $draft;
    }

    /** @param array<string, int> $counts */
    private function checkCounts(StatementDraft $draft, array $counts): void
    {
        foreach (['debit' => 'dugovnih', 'credit' => 'potražnih'] as $side => $label) {
            $found = count(array_filter($draft->lines, fn ($l) => $l->$side !== null && ! Money::isZero($l->$side)));
            if (isset($counts[$side]) && $counts[$side] !== $found) {
                $draft->warnings[] = "Broj $label stavki na izvodu je {$counts[$side]}, pročitano je $found.";
            }
        }
    }

    /** @param list<string> $block */
    private function line(array $block, int $creditFrom, StatementDraft $draft): StatementLineDraft
    {
        $line = new StatementLineDraft(bookingDate: $draft->statementDate, valueDate: $draft->statementDate);
        $name = [];
        $purpose = [];
        $afterOrder = false;
        foreach ($block as $row) {
            // podaci o javnim prihodima stoje ispod datuma, pa pripadaju prethodnoj stavci
            if (preg_match('/^\s*(Javni prihodi:|Opština:|Vrsta uplate:|Vrsta prihoda:\s*(.+?)\s*$)/u', $row, $m)) {
                $previous = end($draft->lines);
                if (isset($m[2]) && $previous !== false) {
                    $previous->raw['tax_revenue'] = $m[2];
                    $previous->description = trim($previous->description.' / '.$m[2], ' /');
                }

                continue;
            }
            if ($line->debit === null && preg_match('/^(.*\s)('.self::AMOUNT.')\s*$/u', $row, $m) && mb_strlen(rtrim($row)) > $creditFrom - 25) {
                $isCredit = mb_strlen(rtrim($row)) > $creditFrom;
                $line->debit = $isCredit ? '0.0000' : Money::parse($m[2]);
                $line->credit = $isCredit ? Money::parse($m[2]) : '0.0000';
                $row = $m[1];
            }
            if (! isset($line->raw['line_no']) && preg_match('/^\s*(\d+)\.(\s.*)?$/u', $row, $m)) {
                $line->raw['line_no'] = (int) $m[1];
                $row = $m[2] ?? '';
            }
            if (preg_match('/\b(\d{2})\.(\d{2})\.(\d{4})\s*$/', $row, $m) && preg_match('/^\s*(Datum:)?\s*\d{2}\.\d{2}\.\d{4}\s*$/u', $row)) {
                $line->valueDate = "$m[3]-$m[2]-$m[1]";

                continue;
            }
            if (preg_match('/^\s*Poziv na br\.\s*\([^)]*\):\s*(.*)$/u', $row, $m)) {
                $line->paymentReference = trim($m[1], " -\t") ?: null;

                continue;
            }
            if (preg_match('/^\s*(?:Nalog:)?\s*(\d{16})?\s*\((\d{10,}-\d+)\)/u', $row, $m)) {
                $line->bankReference = $m[2];
                $line->raw['order_number'] = $m[1] ?: null;
                $afterOrder = true;

                continue;
            }
            if (! $afterOrder && preg_match('/^\s*(?:Račun:)?\s*([0-9A-Z]{14,34})\s*$/u', $row, $m)) {
                $line->counterpartyAccount = $m[1];

                continue;
            }
            $rest = trim(preg_replace('/\s+/u', ' ', preg_replace('/Račun:|Nalog:|Datum:|Šifra pl\.:\s*\d*/u', '', $row)));
            if ($rest !== '') {
                $afterOrder ? $purpose[] = $rest : $name[] = $rest;
            }
        }
        $line->counterpartyName = implode(' ', $name) ?: null;
        $line->description = trim(implode(' ', $purpose), ' /') ?: null;

        // plaćanje u inostranstvo: banka prijavi samo opis, primalac je iza reference
        if ($line->counterpartyName === null && preg_match('/^Prijenos sredstava za pokriće po ino pla[cć]anju.*\/\s*(.+)$/u', (string) $line->description, $m)) {
            $line->counterpartyName = trim($m[1]);
        }

        return $line;
    }

    /**
     * Nazivi i iznosi zbirnog dijela idu istim redoslijedom, ali naziv i njegov iznos mogu biti u susjednim redovima.
     *
     * @param  list<string>  $rows
     * @return array<string, int> broj stavki po strani
     */
    private function summary(StatementDraft $draft, array $rows): array
    {
        $labels = [];
        $last = -1;
        $counts = [];
        foreach ($rows as $i => $row) {
            foreach (self::SUMMARY as $text => $key) {
                if (str_contains($row, $text)) {
                    $labels[] = $key;
                    $last = $i;
                    if (preg_match('/stavki (?:duguje|potražuje):\s*(\d+)(?=\s|$)/u', $row, $m)) {
                        $counts[$key] = (int) $m[1];
                    }
                }
            }
        }
        preg_match_all('/(?<=\s)'.self::AMOUNT.'(?=\s|$)/u', implode("\n", array_slice($rows, 0, $last + 2)), $m);
        if ($labels === [] || count($m[0]) !== count($labels)) {
            $draft->warnings[] = 'Zbirni dio izvoda nije pročitan.';

            return $counts;
        }
        $values = array_combine($labels, array_map(Money::parse(...), $m[0]));
        $draft->openingBalance = $values['opening'] ?? null;
        $draft->totalDebit = $values['debit'] ?? null;
        $draft->totalCredit = $values['credit'] ?? null;
        $draft->closingBalance = $values['closing'] ?? null;
        if (isset($values['limit'], $values['unused'])) {
            $draft->meta['credit_limit'] = $values['limit'];
            $draft->meta['credit_drawn'] = Money::sub($values['limit'], $values['unused']);
        }

        return $counts;
    }
}
