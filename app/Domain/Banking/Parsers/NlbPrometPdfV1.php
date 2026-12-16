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
 * - iznosi 1,234.56. Izvod ne navodi valutu. Kartične uplate nose oznaku terminala („Term ID“), provizija je posebna stavka.
 */
final class NlbPrometPdfV1 implements StatementParser
{
    private const AMOUNT = '-?[0-9]{1,3}(?:,[0-9]{3})*\.[0-9]{2}';

    public function name(): string
    {
        return 'nlb_promet_pdf_v1';
    }

    public function supports(string $text, array $meta): bool
    {
        return str_contains($text, 'NLB Banka') && str_contains($text, 'Izvjestaj o promjenama na racunu');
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
        if (preg_match('/Dozvoljeno prekoracenje:\s*(\d+(?:\.\d{2})?)\b/', $text, $m)) {
            $draft->meta['credit_limit'] = Money::fromMachine($m[1]);
        }
        $amount = '('.self::AMOUNT.')';
        if (preg_match('/^\s*'.$amount.'\s+'.$amount.'\s+'.$amount.'\s+'.$amount.'\s*$/m', $text, $m)) {
            [$draft->openingBalance, $draft->totalDebit, $draft->totalCredit, $draft->closingBalance] = array_map(Money::parse(...), array_slice($m, 1));
        }

        $purposeAt = 80;
        $block = null;
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^(.*Refer\. broj\s+)Svrha doznake/', $line, $m)) {
                $purposeAt = mb_strlen($m[1]);
            }
            $starts = preg_match('/^\s*\d{3}-\d{3}-\d{8}-\d{2}(\s|$)/', $line) === 1;
            if ($starts || preg_match('/^\s*Prethodno stanje/', $line)) {
                $this->finish($draft, $block, $purposeAt);
                $block = $starts ? [] : null;
            }
            if ($block !== null && trim($line) !== '') {
                $block[] = $line;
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
        foreach ($block as $row) {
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
            }
            if ($line->bankReference === null && preg_match('/(?<=\s)(\d{8,}(?:\/\d+)?)\s*$/', $left, $m)) {
                $line->bankReference = $m[1];
            }
            if ($line->valueDate === null && preg_match('/^\s*(\d{2})\.(\d{2})\.(\d{2})\s+(.*)$/u', $left, $m)) {
                $line->valueDate = "20$m[3]-$m[2]-$m[1]";
                $line->counterpartyName = trim($m[4]) ?: null;
            }
        }
        $line->description = implode(' ', $purpose) ?: null;
        if (preg_match('/Term ID\s+(\S+)/', (string) $line->description, $m)) {
            $line->raw['terminal_id'] = $m[1];
        }
        $draft->lines[] = $line;
    }
}
