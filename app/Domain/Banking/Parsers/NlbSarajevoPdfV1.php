<?php

namespace App\Domain\Banking\Parsers;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\Dto\StatementLineDraft;
use App\Domain\Money\Money;

/**
 * NLB Banka d.d. Sarajevo (računi 132…), dnevni PDF izvod (JasperReports). Ulaz: tekst u layout obliku.
 *
 * POTVRĐENO na jednom stvarnom izvodu s jednom stavkom (14.12.2026):
 * - „IZVOD broj:“, „Datum izvoda:“, „Broj računa:“, „Stari saldo:“, „Ukupan promet“ (duguje, potražuje), „Novo stanje“;
 * - stavka: redni broj, račun druge strane, duguje i potražuje u jednom redu, a broj naloga u redu ispod;
 * - iznosi u formatu 1,755.54; izvod ne navodi valutu (stoji samo u nazivu fajla).
 *
 * PRETPOSTAVKE: više stavki, prelom naziva i svrhe u više redova i više stranica. Iznose štite kontrole izvoda.
 */
final class NlbSarajevoPdfV1 implements StatementParser
{
    private const AMOUNT = '-?[0-9]{1,3}(?:,[0-9]{3})*\.[0-9]{2}';

    public function name(): string
    {
        return 'nlb_sarajevo_pdf_v1';
    }

    public function supports(string $text, array $meta): bool
    {
        return preg_match('/IZVOD\s+broj:/u', $text) === 1
            && preg_match('/Broj računa:\s*132\d{13}/u', $text) === 1
            && str_contains($text, 'Stari saldo');
    }

    public function parse(string $text, array $meta): StatementDraft
    {
        $text = str_replace(["\r\n", "\f"], ["\n", "\n"], $text);
        $draft = new StatementDraft(bankCode: 'nlb-sa', parser: $this->name());
        if (preg_match('/IZVOD\s+broj:\s*0*(\d+)/u', $text, $m)) {
            $draft->statementNumber = $m[1];
        }
        if (preg_match('/Datum izvoda:\s*(\d{2})\.(\d{2})\.(\d{4})/u', $text, $m)) {
            $draft->statementDate = "$m[3]-$m[2]-$m[1]";
        }
        if (preg_match('/Broj računa:\s*(132\d{13})/u', $text, $m)) {
            $draft->accountNumber = $m[1];
        }
        if (preg_match('/_(BAM|EUR|USD)\.pdf$/i', (string) ($meta['filename'] ?? ''), $m)) {
            $draft->currency = strtoupper($m[1]);
        }
        if ($draft->statementNumber === null || $draft->statementDate === null || $draft->accountNumber === null) {
            throw new ParseException('NLB Sarajevo izvod: nedostaje broj izvoda, datum ili račun u zaglavlju.');
        }
        $draft->openingBalance = $this->amountAfter('Stari saldo:', $text);
        $draft->closingBalance = $this->amountAfter('Novo stanje', $text);
        if (preg_match('/Ukupan promet\s+('.self::AMOUNT.')\s+('.self::AMOUNT.')/u', $text, $m)) {
            [$draft->totalDebit, $draft->totalCredit] = [Money::parse($m[1]), Money::parse($m[2])];
        }

        $rows = $this->tableRows($text);
        $anchors = array_keys(array_filter($rows, fn ($r) => isset($r['no'])));
        // Neki ekstraktori prvi red naziva daju iznad reda s iznosima; tada to važi za svaku stavku.
        $nameAbove = $anchors !== [] && $anchors[0] > 0;
        $current = null;
        foreach ($rows as $i => $row) {
            if (isset($row['no'])) {
                $current = count($draft->lines);
                $draft->lines[] = new StatementLineDraft(bookingDate: $draft->statementDate, valueDate: $draft->statementDate,
                    counterpartyAccount: $row['account'] ?? null, debit: $row['debit'], credit: $row['credit'], raw: ['line_no' => $row['no'], 'name' => [], 'purpose' => []]);
                if ($nameAbove && $i > 0 && ! isset($rows[$i - 1]['no'])) {
                    $this->append($draft->lines[$current], $rows[$i - 1]);
                }
            }
            if ($current === null || ($nameAbove && ! isset($row['no']) && isset($rows[$i + 1]['no']))) {
                continue; // red pripada sljedećoj stavci
            }
            $this->append($draft->lines[$current], $row);
        }
        foreach ($draft->lines as $n => $line) {
            $line->counterpartyName = implode(' ', $line->raw['name']) ?: null;
            $line->description = implode(' ', $line->raw['purpose']) ?: null;
            unset($line->raw['name'], $line->raw['purpose']);
            if ($line->raw['line_no'] !== $n + 1) {
                $draft->warnings[] = 'Redni broj stavke '.$line->raw['line_no'].' nije očekivani '.($n + 1).'.';
            }
        }

        return $draft;
    }

    /** @return list<array<string, mixed>> redovi tabele: stavka s iznosima ili nastavak (broj naloga, naziv, svrha) */
    private function tableRows(string $text): array
    {
        $rows = [];
        $purposeAt = null;
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^(.*)Svrha doznake\s+Duguje/u', $line, $m)) {
                $purposeAt = mb_strlen($m[1]);

                continue;
            }
            if (preg_match('/Ukupan promet|Novo stanje/u', $line)) {
                break;
            }
            if ($purposeAt === null || trim($line) === '' || preg_match('/Strana\s+\d+\s+od|Broj računa|zaduž\.\/odobrenja|IZVOD\s+broj|Naziv komitenta|Stari saldo/u', $line)) {
                continue;
            }
            $row = [];
            if (preg_match('/^(\s*(\d+)(?:\s+(\d{10,18}))?)(\s.*?)\s+('.self::AMOUNT.')\s+('.self::AMOUNT.')\s*$/u', $line, $m)) {
                $row = ['no' => (int) $m[2], 'account' => $m[3] ?: null, 'debit' => Money::parse($m[5]), 'credit' => Money::parse($m[6])];
                $line = str_repeat(' ', mb_strlen($m[1])).$m[4];
            } elseif (preg_match('/^(\s*(\d{10,20}(?:\/\d{2})?))(?=\s|$)(.*)$/u', $line, $m)) {
                $row = ['order' => $m[2]];
                $line = str_repeat(' ', mb_strlen($m[1])).$m[3];
            }
            preg_match_all('/\S+(?: \S+)*/u', $line, $segments, PREG_OFFSET_CAPTURE);
            foreach ($segments[0] as [$segment, $byte]) {
                $at = mb_strlen(substr($line, 0, $byte));
                $row[$at >= $purposeAt - 3 ? 'purpose' : 'name'][] = $segment;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function append(StatementLineDraft $line, array $row): void
    {
        // račun druge strane može stajati u redu ispod iznosa, a broj naloga ispod njega
        if (isset($row['order']) && $line->counterpartyAccount === null && preg_match('/^\d{16}$/', $row['order'])) {
            $line->counterpartyAccount = $row['order'];
        } else {
            $line->bankReference ??= $row['order'] ?? null;
        }
        foreach (['name', 'purpose'] as $key) {
            array_push($line->raw[$key], ...($row[$key] ?? []));
        }
    }

    private function amountAfter(string $label, string $text): ?string
    {
        return preg_match('/'.preg_quote($label, '/').'\s+('.self::AMOUNT.')/u', $text, $m) ? Money::parse($m[1]) : null;
    }
}
