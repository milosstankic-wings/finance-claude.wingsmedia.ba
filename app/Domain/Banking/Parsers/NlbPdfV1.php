<?php

namespace App\Domain\Banking\Parsers;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\Dto\StatementLineDraft;
use App\Domain\Money\Money;

/**
 * NLB Banka a.d. (Banja Luka, ekspozitura Brčko), PDF izvod koji generiše Oracle AS-PDF („abrep043“).
 * Ulaz: tekst u layout obliku (vlastiti ekstraktor ili pdftotext -layout).
 *
 * POTVRĐENO na dva stvarna izvoda deviznog (USD) računa, jedna stranica, 2026:
 * - zaglavlje: „IZVOD broj: N“, „Datum: dd.mm.gggg“, „Racun: broj“, „IBAN: BAxx xxxx …“, „Valuta: USD“;
 * - blokovi „Prethodno stanje“, „Ukupan dnevni promet“, „Novo stanje“: red u valuti računa stoji IZNAD naziva bloka,
 *   red u KM ISPOD naziva (iza engleskog prevoda);
 * - svaka stavka ima dva reda: 1) datum knjiženja, referenca banke, opis, valuta računa, duguje, potražuje;
 *   2) datum valute, broj dokumenta („243342915/26“), KM, duguje, potražuje u KM protivvrijednosti;
 *   između njih može biti nastavak opisa (npr. broj naloga);
 * - „Obracun kursnih razlika“ ima 0,00 u valuti računa, a KM protivvrijednost ≠ 0: to je revalorizacija, ne promet;
 * - iznosi su u formatu 1.234,56 (do proljeća 2026) ili 1,234.56.
 *
 * PRETPOSTAVKE (nisu viđene na primjerima, označene upozorenjem u draftu kad se dese):
 * - višestranični izvodi: zaglavlje tabele se ponavlja, stavke se nastavljaju preko „\f“;
 * - KM (BAM) računi: stavka ima samo jedan red u KM; blokovi stanja imaju samo KM red;
 * - EUR računi se ponašaju kao USD.
 */
final class NlbPdfV1 implements StatementParser
{
    private const AMOUNT = '(-?[0-9]{1,3}(?:\.[0-9]{3})*,[0-9]{2}|-?[0-9]{1,3}(?:,[0-9]{3})*\.[0-9]{2}|-?[0-9]+[.,][0-9]{2})';

    private const DATE = '([0-3][0-9]\.[01][0-9]\.[12][0-9]{3})';

    public function name(): string
    {
        return 'nlb_pdf_v1';
    }

    public function supports(string $text, array $meta): bool
    {
        return str_contains($text, 'NLB Banka')
            && preg_match('/IZVOD\s+broj/i', $text) === 1
            && preg_match('/Prethodno stanje/i', $text) === 1;
    }

    public function parse(string $text, array $meta): StatementDraft
    {
        $text = str_replace("\r\n", "\n", $text);
        // jedan PDF može nositi izvode za više valuta (viđeno 30.04.2026: EUR pa USD): čita se samo prvi, uz upozorenje
        $parts = preg_split('/^(?=.*NLB Banka a\.d\.)/mu', $text);
        $heads = array_values(array_filter($parts, fn ($p) => preg_match('/IZVOD\s+broj/i', $p) === 1));
        $draft = new StatementDraft(bankCode: 'nlb', parser: $this->name());
        $id = fn (string $p): string => (preg_match('/IZVOD\s+broj:[^\n]*?(\d+)?\s*$/im', $p, $a) ? ($a[1] ?? '') : '').'|'.(preg_match('/Valuta:\s*([A-Z]{3})/u', $p, $b) ? $b[1] : '');
        if (count($heads) > 1 && $id($heads[0]) !== $id($heads[1])) {
            $text = $heads[0];
            $draft->warnings[] = 'PDF sadrži više izvoda; pročitan je samo prvi. Ostale uvezi iz njihovih fajlova.';
        }

        if (preg_match('/IZVOD\s+broj:\s*(\d+)/i', $text, $m) || preg_match('/IZVOD\s+broj:[^\n]*\n\s*(\d{1,4})\s*$/im', $text, $m)) {
            $draft->statementNumber = $m[1];
        }
        if (preg_match('/Datum:\s*'.self::DATE.'/u', $text, $m)) {
            $draft->statementDate = $this->isoDate($m[1]);
        }
        if (preg_match('/Ra[cč]un:\s*([0-9A-Z\-]+)/u', $text, $m)) {
            $draft->accountNumber = $m[1];
        }
        if (preg_match('/IBAN:\s*([A-Z]{2}[0-9]{2}(?:\s?[0-9A-Z]{4}){2,7}(?:\s?[0-9A-Z]{1,4})?)/u', $text, $m)) {
            $draft->iban = trim($m[1]);
        }
        if (preg_match('/Valuta:\s*([A-Z]{3})\b/u', $text, $m)) {
            $draft->currency = $m[1] === 'KM' ? 'BAM' : $m[1];
        }
        if ($draft->statementNumber === null || $draft->statementDate === null || $draft->currency === null) {
            throw new ParseException('NLB izvod: nedostaje broj izvoda, datum ili valuta u zaglavlju.');
        }

        $accountCur = $draft->currency === 'BAM' ? 'KM' : $draft->currency;
        $lines = explode("\n", $text);
        $pages = substr_count($text, "\f") + 1;
        if ($pages > 1) {
            $draft->warnings[] = 'Višestranični izvod: format stranica poslije prve nije potvrđen na primjerima.';
        }

        // 1) prvo izdvoji redove tabele: transakcijski (počinju datumom), redovi sa iznosima bez datuma i nazive blokova
        $rows = [];
        $inTable = false;
        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed === "\f") {
                continue;
            }
            if (! $inTable) {
                if (preg_match('/Duguje/u', $line) && preg_match('/Potra[žz]uje/u', $line)) {
                    $inTable = true;
                }

                continue;
            }
            if (preg_match('/^(knji[žz]enja\/valute|Booking\/Value Date|Datum\s+Referenca)/u', $trimmed)) {
                continue; // ponovljeno zaglavlje tabele (sljedeća stranica)
            }
            if (preg_match('/^\d{2}\.\d{2}\.\d{2} \d{2}:\d{2}:\d{2} - |^NAPOMENA|^Informaciju o visini|^Strana \d+ od/u', $trimmed)) {
                continue; // podnožje
            }
            if (preg_match('/^'.self::DATE.'\s+(\S+)\s*(.*?)\s+(USD|EUR|KM|BAM|CHF|GBP)\s+'.self::AMOUNT.'\s+'.self::AMOUNT.'\s*$/u', $trimmed, $m)) {
                $rows[] = ['type' => 'tx', 'date' => $this->isoDate($m[1]), 'ref' => $m[2], 'desc' => trim($m[3]), 'cur' => $m[4], 'debit' => Money::parse($m[5]), 'credit' => Money::parse($m[6]), 'line' => $i];

                continue;
            }
            if (preg_match('/^(USD|EUR|KM|BAM|CHF|GBP)\s+'.self::AMOUNT.'\s+'.self::AMOUNT.'\s*$/u', $trimmed, $m)) {
                $rows[] = ['type' => 'amounts', 'cur' => $m[1], 'debit' => Money::parse($m[2]), 'credit' => Money::parse($m[3]), 'line' => $i];

                continue;
            }
            if (preg_match('/^(USD|EUR|KM|BAM|CHF|GBP)\s+'.self::AMOUNT.'\s*$/u', $trimmed, $m)) {
                $rows[] = ['type' => 'balance', 'cur' => $m[1], 'amount' => Money::parse($m[2]), 'line' => $i];

                continue;
            }
            // noviji izgled: iznos u valuti računa stoji u istom redu s nazivom bloka
            if (preg_match('/^(Prethodno stanje|Ukupan dnevni promet|Novo stanje)\s+([A-Z]{2,3})\s+'.self::AMOUNT.'(?:\s+'.self::AMOUNT.')?\s*$/u', $trimmed, $m)) {
                $rows[] = ['type' => 'label', 'label' => $m[1], 'line' => $i];
                $rows[] = isset($m[4])
                    ? ['type' => 'amounts', 'cur' => $m[2], 'debit' => Money::parse($m[3]), 'credit' => Money::parse($m[4]), 'line' => $i, 'block' => $m[1]]
                    : ['type' => 'balance', 'cur' => $m[2], 'amount' => Money::parse($m[3]), 'line' => $i, 'block' => $m[1]];

                continue;
            }
            if (preg_match('/^(Prethodno stanje|Ukupan dnevni promet|Novo stanje)/u', $trimmed, $m)) {
                $rows[] = ['type' => 'label', 'label' => $m[1], 'line' => $i];

                continue;
            }
            if (preg_match('/^(Opening balance|Total Daily Debit\/Credit|Closing balance)/u', $trimmed)) {
                continue;
            }
            // sve ostalo je nastavak opisa stavke
            $rows[] = ['type' => 'text', 'text' => $trimmed, 'line' => $i];
        }
        if (! $inTable) {
            throw new ParseException('NLB izvod: nije pronađeno zaglavlje tabele (Duguje/Potražuje).');
        }

        // 2) blokovi stanja: red u valuti računa pripada SLJEDEĆEM nazivu bloka, red u KM PRETHODNOM (potvrđeno na primjerima).
        $blocks = ['Prethodno stanje' => [], 'Ukupan dnevni promet' => [], 'Novo stanje' => []];
        $labelIdx = array_keys(array_filter($rows, fn ($r) => $r['type'] === 'label'));
        foreach ($rows as $idx => $row) {
            if ($row['type'] !== 'balance' && $row['type'] !== 'amounts') {
                continue;
            }
            if (isset($row['block'])) {
                $blocks[$row['block']][] = $row;

                continue;
            }
            $prev = null;
            $next = null;
            foreach ($labelIdx as $li) {
                if ($li < $idx) {
                    $prev = $li;
                } elseif ($next === null) {
                    $next = $li;
                }
            }
            $isAccountCur = $row['cur'] === $accountCur;
            $target = $isAccountCur ? $next : $prev;
            if ($draft->currency === 'BAM' && $row['cur'] === 'KM') {
                // KM račun: nije viđeno; uzmi bliži naziv bloka
                $target = ($next !== null && ($prev === null || $next - $idx <= $idx - $prev)) ? $next : $prev;
            }
            if ($target === null) {
                continue;
            }
            $blocks[$rows[$target]['label']][] = $row;
        }
        $pick = function (array $block, bool $accountCurrency) use ($accountCur): ?array {
            foreach ($block as $r) {
                if (($r['cur'] === $accountCur) === $accountCurrency) {
                    return $r;
                }
            }

            return null;
        };
        $opening = $pick($blocks['Prethodno stanje'], true);
        $closing = $pick($blocks['Novo stanje'], true);
        $totals = $pick($blocks['Ukupan dnevni promet'], true);
        $draft->openingBalance = $opening['amount'] ?? null;
        $draft->closingBalance = $closing['amount'] ?? null;
        $draft->totalDebit = $totals['debit'] ?? null;
        $draft->totalCredit = $totals['credit'] ?? null;
        $openingKm = $pick($blocks['Prethodno stanje'], false);
        $closingKm = $pick($blocks['Novo stanje'], false);
        $draft->meta['opening_balance_bam'] = $openingKm['amount'] ?? null;
        $draft->meta['closing_balance_bam'] = $closingKm['amount'] ?? null;
        foreach (['openingBalance' => 'prethodno stanje', 'closingBalance' => 'novo stanje', 'totalDebit' => 'ukupan dnevni promet'] as $prop => $label) {
            if ($draft->$prop === null) {
                $draft->warnings[] = "Nije pročitano: $label.";
            }
        }

        // 3) stavke: prvi red u valuti računa otvara stavku; red u KM je protivvrijednost; tekst između je nastavak opisa
        $current = null;
        $lineNo = 0;
        $flush = function () use (&$current, $draft, &$lineNo) {
            if ($current !== null) {
                $lineNo++;
                $current->raw['line_no'] = $lineNo;
                $draft->lines[] = $current;
                $current = null;
            }
        };
        foreach ($rows as $row) {
            if ($row['type'] === 'label') {
                $flush();

                continue;
            }
            if ($row['type'] === 'tx') {
                if ($row['cur'] === $accountCur) {
                    $flush();
                    $current = new StatementLineDraft(
                        bookingDate: $row['date'],
                        bankReference: $row['ref'],
                        description: $row['desc'] !== '' ? $row['desc'] : null,
                        debit: $row['debit'],
                        credit: $row['credit'],
                        raw: ['currency' => $draft->currency],
                    );
                } elseif ($current !== null && $row['cur'] === 'KM') {
                    $current->valueDate = $row['date'];
                    $current->raw['document_number'] = $row['ref'];
                    $current->raw['debit_bam'] = $row['debit'];
                    $current->raw['credit_bam'] = $row['credit'];
                    if ($row['desc'] !== '') {
                        $current->description = trim(($current->description ?? '').' '.$row['desc']);
                    }
                } else {
                    $draft->warnings[] = "Red stavke u valuti {$row['cur']} bez otvorene stavke (red {$row['line']}): preskočen.";
                }

                continue;
            }
            if ($row['type'] === 'text' && $current !== null) {
                $current->description = trim(($current->description ?? '').' '.$row['text']);
                $current->raw['description_lines'][] = $row['text'];
            }
        }
        $flush();

        foreach ($draft->lines as $line) {
            if (preg_match('/\b(\d{6,12})\b/', (string) $line->description, $pm) && $line->paymentReference === null) {
                // broj naloga/poziva u opisu, samo kao kandidat; stvarni poziv na broj NLB PDF ne prikazuje odvojeno
                $line->raw['reference_candidate'] = $pm[1];
            }
        }

        return $draft;
    }

    private function isoDate(string $ddmmyyyy): string
    {
        [$d, $m, $y] = explode('.', $ddmmyyyy);

        return sprintf('%04d-%02d-%02d', (int) $y, (int) $m, (int) $d);
    }
}
