<?php

namespace App\Domain\Banking\Parsers;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\Dto\StatementLineDraft;
use App\Domain\Money\Money;

/**
 * NLB Banka a.d. Banja Luka, KM račun: „Izvjestaj o promjenama na racunu“ (Intrep007c).
 *
 * POTVRĐENO na dva stvarna višestranična izvoda (14. i 15.12.2026):
 * - stavka počinje računom druge strane 000-000-00000000-00; duguje, potražuje i referenca su u istom ili susjednom redu;
 * - datum transakcije i naziv druge strane su u redu „dd.mm.gg  NAZIV“, svrha je desna kolona;
 * - stanja su u redu s četiri iznosa (prethodno, duguje, potražuje, novo), ponovljenom na više stranica;
 * - postoje dva izgleda: Intrep007c i Intrep007d („Izvještaj“, svrha može početi red iznad stavke, referenca prelomljena);
 * - iznosi su 1.234,56 (do proljeća 2026) ili 1,234.56. Izvod ne navodi valutu. Kartične uplate nose oznaku terminala („Term ID“), provizija je posebna stavka.
 */
final class NlbPrometPdfV1 implements StatementParser
{
    private const AMOUNT = '-?[0-9]{1,3}(?:(?:,[0-9]{3})*\.|(?:\.[0-9]{3})*,)[0-9]{2}';

    public function name(): string
    {
        return 'nlb_promet_pdf_v1';
    }

    public function supports(string $text, array $meta): bool
    {
        return str_contains($text, 'NLB Banka') && preg_match('/Izvje[sš]taj o promjenama na ra[cč]unu/u', $text) === 1;
    }

    public function parse(string $text, array $meta): StatementDraft
    {
        $text = str_replace(["\r\n", "\f"], ["\n", "\n"], $text);
        $draft = new StatementDraft(bankCode: 'nlb', parser: $this->name());
        if (preg_match('/Izvod:\s*(\d+)/', $text, $m)) {
            $draft->statementNumber = $m[1];
        }
        if (preg_match('/na dan:\s*(\d{2})\.(\d{2})\.(\d{4})/', $text, $m)) {
            $draft->statementDate = "$m[3]-$m[2]-$m[1]";
        }
        if (preg_match('/Racun:\s*(\d{3}-\d{3}-\d{8}-\d{2})/', $text, $m)) {
            $draft->accountNumber = $m[1];
        }
        if ($draft->statementNumber === null || $draft->statementDate === null || $draft->accountNumber === null) {
            throw new ParseException('NLB izvještaj o promjenama: nedostaje broj izvoda, datum ili račun u zaglavlju.');
        }
        if (preg_match('/Dozvoljeno prekoracenje:\s*(\d+(?:\.\d{2})?)\s*$/m', $text, $m)) {
            $draft->meta['credit_limit'] = Money::fromMachine($m[1]);
        }
        $amount = '('.self::AMOUNT.')';
        if (preg_match('/^\s*'.$amount.'\s+'.$amount.'\s+'.$amount.'\s+'.$amount.'\s*$/m', $text, $m)) {
            [$draft->openingBalance, $draft->totalDebit, $draft->totalCredit, $draft->closingBalance] = array_map(Money::parse(...), array_slice($m, 1));
        }

        // nalozi na čekanju su tek najavljeni: nisu promet ovog izvoda i nisu u njegovim zbirovima
        $text = preg_split('/^\s*NALOZI NA [CČ]EKANJU/mu', $text, 2)[0];

        $purposeAt = 80;
        $block = null;
        $pending = [];
        $raised = str_contains($text, 'Intrep007d');
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^(.*Refer\. broj\s+)Svrha doznake/u', $line, $m)) {
                $purposeAt = mb_strlen($m[1]);
            }
            if (preg_match('/^\s*(NLB Banka a\.d\.|Racun:? |Naziv ra[cč]|Fah:|Izvod:|na dan:|Dozvoljeno prekoracenje)|Izvje[sš]taj o promjenama|Strana:?\s*(\d+\s*)?od\b|- Intrep\d+|Podaci za uplate javnih/u', $line)) {
                $this->finish($draft, $block, $purposeAt);
                $block = null;

                continue;
            }
            $starts = preg_match('/^\s*\d{3}-\d{3}-\d{8}-\d{2}(\s|$)/', $line) === 1;
            if ($starts || preg_match('/^\s*Prethodno stanje/', $line)) {
                // svrha sljedeće stavke može početi red iznad nje (Intrep007d)
                $above = $starts && $raised && $block !== null && count($block) > 2 && preg_match('/^\s{'.max(0, $purposeAt - 4).',}\S/u', end($block)) ? [array_pop($block)] : [];
                $this->finish($draft, $block, $purposeAt);
                $block = $starts ? [...($above ?: $pending), $line] : null;
                $pending = [];

                continue;
            }
            if ($block !== null && trim($line) !== '') {
                $block[] = $line;
            } elseif ($block === null && preg_match('/^\s{'.max(0, $purposeAt - 4).',}\S/u', $line)) {
                $pending = [$line]; // prva stavka na stranici
            }
        }
        $this->finish($draft, $block, $purposeAt);

        return $draft;
    }

    /** @param list<string>|null $block */
    private function finish(StatementDraft $draft, ?array $block, int $purposeAt): void
    {
        if ($block === null) {
            return;
        }
        $line = new StatementLineDraft(bookingDate: $draft->statementDate, raw: ['line_no' => count($draft->lines) + 1]);
        $purpose = [];
        $loose = [];
        foreach ($block as $row) {
            // referenca i svrha su nekad razdvojene samo jednim razmakom
            if (preg_match('/^(.*?\s\d{8,}(?:\/\d*)?) (\S.*)$/u', $row, $m) && abs(mb_strlen($m[1]) - $purposeAt) <= 12) {
                $row = str_pad($m[1], $purposeAt + strlen($m[1]) - mb_strlen($m[1])).'  '.$m[2];
            }
            $left = $row;
            // svrha je desna kolona; naziv druge strane smije ući u nju samo ako nema razmaka između
            if (preg_match_all('/\S+(?: \S+)*/u', $row, $segments, PREG_OFFSET_CAPTURE)) {
                foreach ($segments[0] as [$segment, $byte]) {
                    if (mb_strlen(substr($row, 0, $byte)) >= $purposeAt - 4) {
                        $purpose[] = trim(preg_replace('/\s+/u', ' ', substr($row, $byte)));
                        $left = substr($row, 0, $byte);
                        break;
                    }
                }
            }
            if ($line->counterpartyAccount === null && preg_match('/^\s*(\d{3}-\d{3}-\d{8}-\d{2})/', $left, $m)) {
                $line->counterpartyAccount = str_replace('-', '', $m[1]);
            }
            if ($line->debit === null && preg_match('/(?<=\s)('.self::AMOUNT.')\s+('.self::AMOUNT.')(?=\s|$)/', $left, $m)) {
                [$line->debit, $line->credit] = [Money::parse($m[1]), Money::parse($m[2])];
            } elseif ($line->debit === null && preg_match('/^(.*\s)('.self::AMOUNT.')(?=\s|$)/u', $left, $m)) {
                $loose[mb_strlen($m[1].$m[2])] = $m[2];
            }
            if ($line->bankReference === null && preg_match('/(?<=\s)(\d{8,}(?:\/\d*)?)\s*$/', $left, $m)) {
                $line->bankReference = $m[1];
            } elseif ($line->bankReference !== null && str_ends_with($line->bankReference, '/') && preg_match('/\s(\d{1,2})\s*$/', $left, $m)) {
                $line->bankReference .= $m[1];
                $left = substr($left, 0, strrpos($left, $m[1]));
            }
            if ($line->valueDate === null && preg_match('/^\s*(\d{2})\.(\d{2})\.(\d{2})\s+(.*)$/u', $left, $m)) {
                $line->valueDate = "20$m[3]-$m[2]-$m[1]";
                $line->counterpartyName = trim($m[4]) ?: null;
            }
        }
        // iznosi prelomljeni u dva reda: lijeva kolona je duguje, desna potražuje
        if ($line->debit === null && count($loose) === 2) {
            ksort($loose);
            [$line->debit, $line->credit] = array_map(Money::parse(...), array_values($loose));
        }
        $line->description = implode(' ', $purpose) ?: null;
        if (preg_match('/Term ID\s+(\S+)/', (string) $line->description, $m)) {
            $line->raw['terminal_id'] = $m[1];
        }
        // kupovina poslovnom karticom: banka navodi sebe, a prodavac je iza broja autorizacije
        if (preg_match('/Kartica \S+ Broj autorizacije \S+ (.+)$/u', (string) $line->description, $m)) {
            $line->counterpartyName = trim($m[1]);
            $line->counterpartyAccount = null;
            $line->raw['card_purchase'] = true;
        }
        $draft->lines[] = $line;
    }
}
