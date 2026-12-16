<?php

namespace App\Domain\Extraction;

use App\Domain\Money\Money;
use App\Models\Document;

/**
 * Ekstrakcija polja pravilima (regex + ključne riječi), bez vanjskih servisa.
 * Radi nad latinicom, ćirilicom (transliteracija) i engleskim. Nepoznato ostaje null, nikad izmišljena nula.
 */
class RulesExtractor implements FieldExtractor
{
    private const CYR = [
        'А' => 'A', 'Б' => 'B', 'В' => 'V', 'Г' => 'G', 'Д' => 'D', 'Ђ' => 'Đ', 'Е' => 'E', 'Ж' => 'Ž', 'З' => 'Z', 'И' => 'I', 'Ј' => 'J', 'К' => 'K', 'Л' => 'L', 'Љ' => 'Lj', 'М' => 'M', 'Н' => 'N', 'Њ' => 'Nj', 'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S', 'Т' => 'T', 'Ћ' => 'Ć', 'У' => 'U', 'Ф' => 'F', 'Х' => 'H', 'Ц' => 'C', 'Ч' => 'Č', 'Џ' => 'Dž', 'Ш' => 'Š',
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'ђ' => 'đ', 'е' => 'e', 'ж' => 'ž', 'з' => 'z', 'и' => 'i', 'ј' => 'j', 'к' => 'k', 'л' => 'l', 'љ' => 'lj', 'м' => 'm', 'н' => 'n', 'њ' => 'nj', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'ћ' => 'ć', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'č', 'џ' => 'dž', 'ш' => 'š',
    ];

    private const AMOUNT = '-?\(?\d{1,3}(?:[.,\s]\d{3})*(?:[.,]\d{1,2})?\)?';

    private const DATE = '(\d{1,2}\.\s?\d{1,2}\.\s?(?:\d{4}|\d{2})\.?|\d{4}-\d{2}-\d{2}|\d{1,2}\/\d{1,2}\/\d{4})';

    private const TYPE_RULES = [
        ['credit_note', '/knji[žz]no\s+odobrenje|credit\s*note|knji[žz]na\s+nota|storno\s+(?:faktur|ra[čc]un)/iu'],
        ['proforma', '/predra[čc]un|pro\s?-?forma|ponuda\s+br|quotation|offer\s+no/iu'],
        ['advance_invoice', '/avansn[aiu]\s+(?:faktur|ra[čc]un)|advance\s+invoice|prepayment\s+invoice/iu'],
        ['final_invoice', '/kona[čc]n[aiu]\s+(?:faktur|ra[čc]un)|final\s+invoice/iu'],
        ['delivery_note', '/otpremnic|delivery\s+note|packing\s+list/iu'],
        ['goods_receipt', '/prijemnic|goods\s+receipt/iu'],
        ['customs', '/carinsk[ae]\s+deklaracij|jedinstven[ae]\s+carinsk|customs\s+declaration|\bJCI\b/iu'],
        ['transport', '/\bCMR\b|tovarni\s+list|bill\s+of\s+lading|transportn[aiu]\s+(?:faktur|ra[čc]un|dokument)/iu'],
        ['contract', '/\bugovor\b|\bcontract\b|\bagreement\b/iu'],
        ['statement', '/\bizvod\s+(?:br|broj)|bank\s+statement|izvod\s+po\s+ra[čc]unu/iu'],
        ['invoice', '/\bfaktur[aeu]\b|\bra[čc]un\s+(?:br|broj|no)|\binvoice\b|\brechnung\b|\bfattura\b/iu'],
    ];

    public function name(): string
    {
        return 'rules';
    }

    public function available(): bool
    {
        return true;
    }

    public function extract(Document $document, string $text): FieldSet
    {
        $set = new FieldSet;
        $pages = preg_split('/\f/', $text) ?: [''];
        $orgTaxId = $document->organization?->tax_id;
        $orgVatId = $document->organization?->vat_id;

        foreach ($pages as $i => $raw) {
            $pageNo = $i + 1;
            $t = $this->transliterate($raw);
            $t = str_replace("\u{00A0}", ' ', $t);
            $lines = preg_split('/\R/', $t) ?: [];

            $this->extractType($set, $t, $pageNo);
            $this->extractNumber($set, $lines, $pageNo);
            $this->extractDates($set, $lines, $pageNo);
            $this->extractIdentifiers($set, $t, $pageNo, $orgTaxId, $orgVatId);
            $this->extractIban($set, $t, $pageNo);
            $this->extractAmounts($set, $lines, $pageNo);
            $this->extractCurrency($set, $t, $pageNo);
        }

        $this->extractDirection($set, $this->transliterate($text), $orgTaxId, $orgVatId);

        return $set;
    }

    public function transliterate(string $text): string
    {
        return strtr($text, self::CYR);
    }

    private function extractType(FieldSet $set, string $t, int $pageNo): void
    {
        if ($set->has('document_type')) {
            return;
        }
        $head = mb_substr($t, 0, 1500);
        foreach (self::TYPE_RULES as [$type, $re]) {
            if (preg_match($re, $head)) {
                $set->add(new Field('document_type', $type, 0.8, Field::SOURCE_RULES, $pageNo));

                return;
            }
        }
        foreach (self::TYPE_RULES as [$type, $re]) {
            if (preg_match($re, $t)) {
                $set->add(new Field('document_type', $type, 0.55, Field::SOURCE_RULES, $pageNo));

                return;
            }
        }
    }

    /** @param  list<string>  $lines */
    private function extractNumber(FieldSet $set, array $lines, int $pageNo): void
    {
        $kw = '(?:faktura|racun|račun|invoice|rechnung|predracun|predračun|ponuda|odobrenje|otpremnica)\s*(?:br\.?|broj|no\.?|number|nr\.?|#|:)?\s*:?\s*';
        $num = '([A-Z0-9][A-Z0-9\-\/\.]{2,}[A-Z0-9])';
        foreach ($lines as $line) {
            if (preg_match('/'.$kw.$num.'/iu', $line, $m)) {
                $set->add(new Field('number', rtrim($m[1], '.'), 0.85, Field::SOURCE_RULES, $pageNo));

                return;
            }
            if (preg_match('/(?:broj\s+(?:fakture|racuna|računa|dokumenta)|invoice\s+(?:no|number)|document\s+no)\.?\s*:?\s*'.$num.'/iu', $line, $m)) {
                $set->add(new Field('number', rtrim($m[1], '.'), 0.85, Field::SOURCE_RULES, $pageNo));

                return;
            }
        }
        foreach ($lines as $line) {
            if (preg_match('/\b(?:br\.|no\.|nr\.|#)\s*'.$num.'/iu', $line, $m)) {
                $set->add(new Field('number', rtrim($m[1], '.'), 0.5, Field::SOURCE_RULES, $pageNo));

                return;
            }
        }
    }

    /** @param  list<string>  $lines */
    private function extractDates(FieldSet $set, array $lines, int $pageNo): void
    {
        $rules = [
            'due_date' => ['/rok\s+pla[ćc]anja|datum\s+dospije[ćc]a|dospije[ćc]e|dospijeva|valuta\s+pla[ćc]anja|platiti\s+do|due\s+date|payment\s+due|zahlbar\s+bis|scadenza/iu', 0.85],
            'delivery_date' => ['/datum\s+isporuke|datum\s+prometa|datum\s+otpreme|delivery\s+date|date\s+of\s+supply|lieferdatum/iu', 0.8],
            'issue_date' => ['/datum\s+(?:fakture|ra[čc]una|izdavanja|dokumenta|predra[čc]una)|invoice\s+date|date\s+of\s+issue|rechnungsdatum|^\s*datum\s*:|\bdate\s*:/iu', 0.8],
        ];
        foreach ($lines as $line) {
            foreach ($rules as $field => [$re, $conf]) {
                if ($set->has($field)) {
                    continue;
                }
                if (preg_match($re, $line) && preg_match('/'.self::DATE.'/u', $line, $m)) {
                    $iso = $this->normalizeDate($m[1]);
                    if ($iso !== null) {
                        $set->add(new Field($field, $iso, $conf, Field::SOURCE_RULES, $pageNo));
                    }
                }
            }
        }
        if (! $set->has('issue_date')) {
            foreach ($lines as $line) {
                if (preg_match('/'.self::DATE.'/u', $line, $m)) {
                    $iso = $this->normalizeDate($m[1]);
                    if ($iso !== null) {
                        $set->add(new Field('issue_date', $iso, 0.35, Field::SOURCE_RULES, $pageNo));
                        break;
                    }
                }
            }
        }
    }

    public function normalizeDate(string $raw): ?string
    {
        $raw = preg_replace('/\s+/', '', $raw) ?? $raw;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})\.?$/', $raw, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            if ($y < 100) {
                $y += 2000;
            }
        } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $raw, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }
        if (! checkdate($mo, $d, $y) || $y < 2000 || $y > 2100) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    private function extractIdentifiers(FieldSet $set, string $t, int $pageNo, ?string $orgTaxId, ?string $orgVatId): void
    {
        preg_match_all('/(?<![\d\-])(4\d{12})(?![\d\-])/u', $t, $m);
        $jibs = array_values(array_unique($m[1]));
        foreach ($jibs as $jib) {
            if ($jib === $orgTaxId) {
                $set->add(new Field('organization_tax_id_found', $jib, 0.9, Field::SOURCE_RULES, $pageNo));

                continue;
            }
            if (! $set->has('partner_tax_id')) {
                $conf = preg_match('/(?:JIB|ID\s*broj|identifikacioni\s+broj)\s*:?\s*'.$jib.'/iu', $t) ? 0.9 : 0.7;
                $set->add(new Field('partner_tax_id', $jib, $conf, Field::SOURCE_RULES, $pageNo));
            }
        }
        preg_match_all('/(?:PDV\s*(?:broj|br\.?)?|PIB|VAT\s*(?:no|number|id)?|UID|Ust-?IdNr\.?)\s*:?\s*([A-Z]{0,2}\s?\d{9,13})/iu', $t, $m2);
        foreach ($m2[1] as $vat) {
            $vat = preg_replace('/\s+/', '', $vat);
            if ($vat === $orgVatId || $vat === $orgTaxId) {
                continue;
            }
            if (! $set->has('partner_vat_id')) {
                $set->add(new Field('partner_vat_id', $vat, 0.8, Field::SOURCE_RULES, $pageNo));
            }
        }
    }

    private function extractIban(FieldSet $set, string $t, int $pageNo): void
    {
        if ($set->has('iban')) {
            return;
        }
        if (preg_match_all('/\b([A-Z]{2}\d{2}(?:\s?[A-Z0-9]{4}){2,7}(?:\s?[A-Z0-9]{1,4})?)\b/u', $t, $m)) {
            foreach ($m[1] as $cand) {
                $iban = preg_replace('/\s+/', '', $cand);
                if (strlen($iban) < 15 || strlen($iban) > 34) {
                    continue;
                }
                $valid = $this->ibanChecksumOk($iban);
                $set->add(new Field('iban', $iban, $valid ? 0.95 : 0.5, Field::SOURCE_RULES, $pageNo));
                if ($valid) {
                    return;
                }
            }
        }
        if (preg_match('/(?:ra[čc]un|account|transakcijski\s+ra[čc]un|žiro\s+ra[čc]un)\s*(?:br\.?|broj|no\.?)?\s*:?\s*((?:\d{3}[\s\-]?){3,6})/iu', $t, $m)) {
            $set->add(new Field('bank_account', preg_replace('/\s+/', '', $m[1]), 0.6, Field::SOURCE_RULES, $pageNo));
        }
    }

    public function ibanChecksumOk(string $iban): bool
    {
        $iban = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
        if (! preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }
        $rearranged = substr($iban, 4).substr($iban, 0, 4);
        $numeric = '';
        foreach (str_split($rearranged) as $ch) {
            $numeric .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
        }

        return bcmod($numeric, '97') === '1';
    }

    /** @param  list<string>  $lines */
    private function extractAmounts(FieldSet $set, array $lines, int $pageNo): void
    {
        $rules = [
            'total_amount' => ['/ukupno\s+za\s+(?:pla[ćc]anje|uplatu|naplatu)|iznos\s+za\s+(?:pla[ćc]anje|uplatu)|za\s+uplatu|sveukupno|total\s+(?:due|amount|to\s+pay)|grand\s+total|amount\s+due|gesamtbetrag|totale/iu', 0.9],
            'net_amount' => ['/osnovica|neto\s+iznos|\bneto\b|\bnet\s+(?:amount|total)?\b|subtotal|zwischensumme|imponibile/iu', 0.75],
            'tax_amount' => ['/\bPDV\b(?!\s*(?:broj|br\.|id|:\s*\d{12}))|\bVAT\b(?!\s*(?:no|id|number))|\bporez\b|\bMwSt\b|\bIVA\b/iu', 0.7],
        ];
        $lastTotalCandidate = null;
        foreach ($lines as $line) {
            foreach ($rules as $field => [$re, $conf]) {
                if (! preg_match($re, $line)) {
                    continue;
                }
                $amount = $this->lastAmountOnLine($line);
                if ($amount === null) {
                    continue;
                }
                if ($field === 'tax_amount' && preg_match('/(\d{1,2}(?:[.,]\d{1,2})?)\s*%/u', $line, $pm) && ! $set->has('tax_rate')) {
                    $set->add(new Field('tax_rate', Money::parse($pm[1]), 0.7, Field::SOURCE_RULES, $pageNo));
                }
                $existing = $set->get($field);
                if ($existing === null || $existing->value === null || $existing->confidence < $conf) {
                    $set->add(new Field($field, $amount, $conf, Field::SOURCE_RULES, $pageNo));
                }
            }
            if (preg_match('/\bukupno\b|\btotal\b/iu', $line) && ($a = $this->lastAmountOnLine($line)) !== null) {
                $lastTotalCandidate = $a;
            }
        }
        if (! $set->has('total_amount') && $lastTotalCandidate !== null) {
            $set->add(new Field('total_amount', $lastTotalCandidate, 0.6, Field::SOURCE_RULES, $pageNo));
        }
        $total = $set->get('total_amount');
        if ($total !== null && $total->value !== null && Money::cmp($total->value, '0') < 0) {
            $set->add(new Field('is_negative', '1', 0.9, Field::SOURCE_RULES, $pageNo));
        }
    }

    /** Posljednji iznos u redu; nečitljiv iznos je null. */
    public function lastAmountOnLine(string $line): ?string
    {
        if (! preg_match_all('/(?<![\d.,])(-?\(?\d{1,3}(?:[.,]\d{3})*(?:[.,]\d{1,2})?\)?)(?![\d.,])/u', $line, $m)) {
            return null;
        }
        $candidates = array_filter($m[1], fn ($c) => ! preg_match('/^\(?\d{1,2}\)?$/', $c) && ! preg_match('/^\d{4}$/', $c));
        if ($candidates === []) {
            return null;
        }
        $raw = end($candidates);
        // procenat nije iznos
        if (preg_match('/'.preg_quote($raw, '/').'\s*%/u', $line)) {
            array_pop($candidates);
            $raw = $candidates === [] ? null : end($candidates);
        }

        return $raw === null ? null : Money::parse($raw);
    }

    private function extractCurrency(FieldSet $set, string $t, int $pageNo): void
    {
        $counts = [
            'BAM' => preg_match_all('/\b(?:KM|BAM)\b/u', $t),
            'EUR' => preg_match_all('/\bEUR\b|€/u', $t),
            'USD' => preg_match_all('/\bUSD\b|\$/u', $t),
            'GBP' => preg_match_all('/\bGBP\b|£/u', $t),
            'CHF' => preg_match_all('/\bCHF\b/u', $t),
            'RSD' => preg_match_all('/\bRSD\b|\bdin\b/iu', $t),
        ];
        arsort($counts);
        $best = array_key_first($counts);
        if ($best !== null && $counts[$best] > 0) {
            $existing = $set->get('currency');
            $conf = $counts[$best] >= 3 ? 0.85 : 0.6;
            if ($existing === null || $existing->confidence < $conf) {
                $set->add(new Field('currency', $best, $conf, Field::SOURCE_RULES, $pageNo));
            }
        }
    }

    private function extractDirection(FieldSet $set, string $t, ?string $orgTaxId, ?string $orgVatId): void
    {
        $orgFound = ($orgTaxId && str_contains($t, $orgTaxId)) || ($orgVatId && str_contains($t, $orgVatId));
        $partnerTax = $set->value('partner_tax_id');
        if ($orgFound && $partnerTax === $orgTaxId) {
            $set->warnings[] = 'Organizacija se pojavljuje kao sopstveni dobavljač: provjeri izdavaoca i primaoca.';
        }
        if (! $orgFound) {
            $set->add(new Field('direction', null, 0.0, Field::SOURCE_RULES));

            return;
        }
        $pos = $orgTaxId ? mb_strpos($t, $orgTaxId) : false;
        if ($pos === false && $orgVatId) {
            $pos = mb_strpos($t, $orgVatId);
        }
        $window = mb_strtolower(mb_substr($t, max(0, ($pos ?: 0) - 250), 500));
        $buyerKw = preg_match('/kupac|primalac|naru[čc]ilac|bill\s+to|customer|buyer|ship\s+to|invoice\s+to|platilac|korisnik/u', $window);
        $sellerKw = preg_match('/prodavac|izdavalac|dobavlja[čc]|isporu[čc]ilac|supplier|seller|vendor|from\s*:/u', $window);
        if ($buyerKw && ! $sellerKw) {
            $set->add(new Field('direction', 'in', 0.8, Field::SOURCE_RULES));
        } elseif ($sellerKw && ! $buyerKw) {
            $set->add(new Field('direction', 'out', 0.8, Field::SOURCE_RULES));
        } else {
            // organizacija je u tekstu, ali uloga nije jasna: podrazumijevano ulazni dokument uz nisku pouzdanost
            $set->add(new Field('direction', 'in', 0.4, Field::SOURCE_RULES));
        }
    }
}
